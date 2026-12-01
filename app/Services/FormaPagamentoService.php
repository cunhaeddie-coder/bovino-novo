<?php

namespace App\Services;

use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * VERTICAL-FORMA-PAGAMENTO.md §3/§6 — liquidar() e editar() de uma
 * FormaPagamento já criada por CompraService/CompraInsumoService/VendaService
 * (ou, numa frente seguinte, declarada diretamente com parcelamento). Nunca
 * cria a Obrigação Financeira em si — isso é sempre efeito do registro da
 * operação original.
 */
class FormaPagamentoService
{
    use RegistraEventoDominio;

    /**
     * SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §11 (DA8/DA8b, 30/11/2026) — "quem
     * paga escolhe": $meio é 'dinheiro' (padrão, o que a tela de hoje manda)
     * ou 'especie'.
     *  - a_pagar + especie: a Fazenda ENTREGA o animal; ele sai do rebanho
     *    como uma Venda pelo valor da parcela (VendaService: custo, fiscal,
     *    lote, venda_animal).
     *  - a_receber + especie: a Fazenda RECEBE um animal; ele entra como uma
     *    Compra, com o fornecedor genérico (CompraService), custo = valor.
     * Idempotente: liquidar uma parcela já paga não reprocessa nem lança erro.
     */
    public function liquidar(int $usuarioId, int $formaPagamentoId, ?int $animalId = null, ?float $cotacaoArroba = null, string $meio = 'dinheiro'): array
    {
        $forma = FormaPagamento::with('obrigacaoFinanceira')->findOrFail($formaPagamentoId);
        $fazendaId = $forma->obrigacaoFinanceira->fazenda_id;
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        if ($forma->pago_em !== null) {
            return ['ja_liquidada' => true, 'forma_pagamento' => $forma];
        }

        $direcao = $forma->obrigacaoFinanceira->direcao;
        if (! in_array($meio, ['dinheiro', 'especie'], true)) {
            throw new DomainException("Meio de liquidação precisa ser 'dinheiro' ou 'especie' (recebido: {$meio}).");
        }
        if ($forma->unidade === 'arroba' && ($cotacaoArroba === null || $cotacaoArroba <= 0)) {
            throw new DomainException('Liquidação de Forma de Pagamento em arroba exige cotacaoArroba maior que zero.');
        }
        if ($forma->unidade !== 'arroba' && $cotacaoArroba !== null) {
            throw new DomainException('Cotação de arroba só vale para parcela em arroba.');
        }
        if ($meio === 'dinheiro' && $animalId !== null) {
            throw new DomainException('Liquidação em dinheiro não recebe animalId. Para pagar com animal, use meio=especie.');
        }
        if ($direcao === 'a_receber' && $animalId !== null) {
            throw new DomainException('Conta a receber em espécie não recebe animalId: o animal recebido ainda não existe, nasce na liquidação.');
        }
        if ($meio === 'especie' && $direcao === 'a_pagar' && $animalId === null) {
            throw new DomainException('Liquidação em espécie de conta a pagar exige animalId.');
        }

        // O fornecedor genérico é obtido ANTES de abrir a transação: dentro
        // dela, a releitura após a colisão da UNIQUE veria a foto antiga do
        // MySQL (defeito do Ataque CC de 07/09).
        $fornecedorGenerico = ($meio === 'especie' && $direcao === 'a_receber') ? Fornecedor::genericoDeAnimalRecebido() : null;

        return DB::transaction(function () use ($forma, $usuarioId, $fazendaId, $direcao, $animalId, $cotacaoArroba, $meio, $fornecedorGenerico) {
            // lockForUpdate re-checa pago_em sob concorrência real — duas
            // liquidações concorrentes da mesma Forma de Pagamento nunca
            // processam a mesma liquidação duas vezes. A liquidação trava só
            // a parcela (e o animal e o lote, pela venda), nunca a obrigação.
            $forma = FormaPagamento::where('id', $forma->id)->lockForUpdate()->firstOrFail();
            if ($forma->pago_em !== null) {
                return ['ja_liquidada' => true, 'forma_pagamento' => $forma];
            }

            $hoje = now()->toDateString();
            $valorLiquidadoReais = $forma->unidade === 'arroba'
                ? round((float) $forma->valor * $cotacaoArroba, 2)
                : (float) $forma->valor;

            $dados = [
                'pago_em' => $hoje,
                'meio_liquidacao' => $meio,
                'valor_liquidado_reais' => $valorLiquidadoReais,
            ];
            if ($forma->unidade === 'arroba') {
                $dados['cotacao_arroba_na_liquidacao'] = $cotacaoArroba;
            }
            if ($meio === 'especie') {
                $dados['animal_id'] = $direcao === 'a_pagar'
                    ? $this->entregarAnimal($usuarioId, $forma, $fazendaId, $animalId, $valorLiquidadoReais)
                    : $this->receberAnimal($usuarioId, $forma, $fazendaId, $fornecedorGenerico, $valorLiquidadoReais, $hoje);
            }

            $forma->update($dados);

            // VERTICAL-FORMA-PAGAMENTO.md §4 — evento na mesma transação.
            $this->registrarEvento('forma_pagamento_liquidada', $fazendaId, "forma-pagamento-{$forma->id}", [
                'tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $forma->id,
                'obrigacao_financeira_id' => $forma->obrigacao_financeira_id, 'fazenda_id' => $fazendaId,
            ]);

            return ['ja_liquidada' => false, 'forma_pagamento' => $forma->fresh()];
        });
    }

    /**
     * DA8 — conta a pagar paga com animal: o animal sai como uma Venda pelo
     * valor da parcela (custo, fiscal, lote e venda_animal vêm do
     * VendaService, INV-003). Roda dentro da transação da liquidação, depois
     * da trava da parcela; o VendaService trava o animal e o lote.
     */
    private function entregarAnimal(int $usuarioId, FormaPagamento $forma, int $fazendaId, int $animalId, float $valorLiquidadoReais): int
    {
        app(VendaService::class)->registrar(
            $usuarioId,
            $fazendaId,
            [$animalId],
            $valorLiquidadoReais,
            now()->format('Y-m-d H:i:s'),
            "forma-pagamento-{$forma->id}:especie"
        );

        return $animalId;
    }

    /**
     * DA8b — conta a receber paga com animal: o animal entra como uma Compra,
     * com o fornecedor genérico (provisório até a decisão E1 da etapa 2). O
     * animal nasce sem lote, com custo = valor liquidado; a compra já nasce
     * com a conta a pagar à vista paga.
     */
    private function receberAnimal(int $usuarioId, FormaPagamento $forma, int $fazendaId, Fornecedor $fornecedor, float $valorLiquidadoReais, string $data): int
    {
        $resultado = app(CompraService::class)->registrar(
            $usuarioId,
            $fazendaId,
            $fornecedor->id,
            [$valorLiquidadoReais],
            $data,
            "forma-pagamento-{$forma->id}:recebimento"
        );

        return $resultado['animais'][0]->id;
    }

    /**
     * SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §6 — UPDATE direto é aceitável aqui
     * (diferente de INV-026), mas nunca sem gravar o estado ANTERIOR em
     * formas_pagamento_historico primeiro. INV-031 — a soma das Formas de
     * Pagamento da Obrigação nunca pode passar a divergir do valor total por
     * causa de uma edição.
     *
     * DA9 (A6, 30/11/2026) — valor sempre maior que zero; a conferência da
     * soma acontece DENTRO da transação, com a obrigação travada (ordem das
     * travas: obrigação, depois parcela), senão duas edições ao mesmo tempo
     * passam cada uma pela conferência e estouram o total juntas.
     */
    public function editar(int $usuarioId, int $formaPagamentoId, array $novosDados): FormaPagamento
    {
        $forma = FormaPagamento::with('obrigacaoFinanceira')->findOrFail($formaPagamentoId);
        $fazendaId = $forma->obrigacaoFinanceira->fazenda_id;
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        if (array_key_exists('valor', $novosDados) && (! is_numeric($novosDados['valor']) || (float) $novosDados['valor'] <= 0)) {
            throw new DomainException('O valor da Forma de Pagamento precisa ser maior que zero.');
        }

        return DB::transaction(function () use ($forma, $usuarioId, $novosDados) {
            $obrigacao = ObrigacaoFinanceira::where('id', $forma->obrigacao_financeira_id)->lockForUpdate()->firstOrFail();
            $forma = FormaPagamento::where('id', $forma->id)->lockForUpdate()->firstOrFail();

            if ($forma->pago_em !== null) {
                throw new DomainException('Forma de Pagamento já liquidada não pode ser editada — o histórico real da liquidação é definitivo.');
            }

            $dadosEditaveis = array_intersect_key($novosDados, array_flip(['nome', 'valor', 'unidade', 'vencimento']));

            if (array_key_exists('valor', $dadosEditaveis) || array_key_exists('unidade', $dadosEditaveis)) {
                $unidade = $dadosEditaveis['unidade'] ?? $forma->unidade;
                $valor = (float) ($dadosEditaveis['valor'] ?? $forma->valor);
                $soma = $this->somaEmReais($obrigacao->formasPagamento()->where('id', '!=', $forma->id)->get())
                    + ($unidade === 'arroba' ? 0.0 : $valor);
                if (round($soma, 2) > round((float) $obrigacao->valor, 2)) {
                    throw new DomainException('A soma das Formas de Pagamento não pode ultrapassar o valor total da operação (INV-031).');
                }
            }

            FormaPagamentoHistorico::create([
                'forma_pagamento_id' => $forma->id,
                'nome' => $forma->nome,
                'valor' => $forma->valor,
                'unidade' => $forma->unidade,
                'vencimento' => $forma->vencimento,
                'alterado_em' => now(),
                'alterado_por' => $usuarioId,
            ]);

            $forma->update($dadosEditaveis);
            $this->completarDiferenca($forma);

            return $forma->fresh();
        });
    }

    /**
     * Soma das parcelas em reais: dinheiro pelo valor; arroba já liquidada pelo
     * valor liquidado em reais; arroba pendente como zero (o valor dela em
     * reais só existe na liquidação, e nunca é negativo).
     */
    private function somaEmReais($formas): float
    {
        return (float) $formas->sum(function (FormaPagamento $f) {
            if ($f->unidade === 'arroba') {
                return $f->pago_em !== null ? (float) $f->valor_liquidado_reais : 0.0;
            }

            return (float) $f->valor;
        });
    }

    /**
     * INV-031 — decisão do produtor (27/10/2026, opção A): editar para menos
     * nunca deixa a soma abaixo do total. A diferença vira uma Forma nova,
     * pendente, em dinheiro, com o mesmo vencimento da editada. Com Forma em
     * arroba ainda não liquidada, o valor em reais só existe na liquidação
     * (pagar em arroba é aceitar a cotação do dia): aí a soma não é
     * comparável e nenhuma diferença é criada por cotação adivinhada.
     */
    private function completarDiferenca(FormaPagamento $editada): void
    {
        $obrigacao = $editada->obrigacaoFinanceira()->firstOrFail();
        $formas = $obrigacao->formasPagamento()->get();
        if ($formas->contains(fn (FormaPagamento $f) => $f->unidade === 'arroba' && $f->pago_em === null)) {
            return;
        }

        $diferenca = round((float) $obrigacao->valor - $this->somaEmReais($formas), 2);
        if ($diferenca <= 0) {
            return;
        }

        FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => "Diferença de {$editada->nome}",
            'unidade' => 'dinheiro',
            'valor' => $diferenca,
            'data' => now(),
            'vencimento' => $editada->vencimento,
            'pago_em' => null,
        ]);
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }
}
