<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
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
     *    como uma Venda pelo valor da troca (VendaService: custo, fiscal,
     *    lote, venda_animal).
     *  - a_receber + especie: a Fazenda RECEBE um animal; ele entra como uma
     *    Compra, com o fornecedor genérico (CompraService), custo = valor da
     *    troca.
     * Etapa 1d (DA24 a DA29, 01/12/2026): o valor do animal na troca (V) pode
     * diferir do valor da parcela em reais (X). Sem $valorAnimal, V = X (o
     * comportamento da 1b). D = V - X; D diferente de zero pede o acerto
     * ('dinheiro' agora, ou 'aberto' com vencimento): V maior, a diferença é
     * parcela da conta da venda/compra do animal; V menor, a parcela é
     * dividida e o resto nasce na mesma conta.
     * Idempotente: liquidar uma parcela já paga não reprocessa nem lança erro.
     *
     * @return array{ja_liquidada: bool, forma_pagamento: FormaPagamento, troca: ?array}
     */
    public function liquidar(
        int $usuarioId,
        int $formaPagamentoId,
        ?int $animalId = null,
        ?float $cotacaoArroba = null,
        string $meio = 'dinheiro',
        ?float $valorAnimal = null,
        ?string $acertoDiferenca = null,
        ?string $vencimentoDiferenca = null,
        ?string $pagoEm = null,
        ?string $chaveDoPedido = null,
    ): array {
        $forma = FormaPagamento::with('obrigacaoFinanceira')->find($formaPagamentoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $forma?->obrigacaoFinanceira->fazenda_id);
        $fazendaId = $forma->obrigacaoFinanceira->fazenda_id;

        if ($forma->pago_em !== null || ($chaveDoPedido !== null && $this->pagamentoDoPedido($forma, $fazendaId, $chaveDoPedido))) {
            return $this->jaLiquidada($forma, $fazendaId);
        }
        $horario = HojeDaFazenda::de($fazendaId);
        $this->recusarSeCancelada($forma, $horario);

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
        $this->validarCamposDaTroca($meio, $valorAnimal, $acertoDiferenca, $vencimentoDiferenca);

        // O fornecedor genérico é obtido ANTES de abrir a transação: dentro
        // dela, a releitura após a colisão da UNIQUE veria a foto antiga do
        // MySQL (defeito do Ataque CC de 07/09).
        $fornecedorGenerico = ($meio === 'especie' && $direcao === 'a_receber') ? Fornecedor::genericoDeAnimalRecebido() : null;

        // DE8, LC22: o dia do pagamento é o escolhido (só `Y-m-d`; o formato o controller confere) ou o de hoje da fazenda.
        // Não pode ser depois de hoje; antes não há limite.
        if ($pagoEm !== null && $pagoEm > $horario->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        return DB::transaction(function () use ($forma, $usuarioId, $fazendaId, $horario, $direcao, $animalId, $cotacaoArroba, $meio, $fornecedorGenerico, $valorAnimal, $acertoDiferenca, $vencimentoDiferenca, $pagoEm, $chaveDoPedido) {
            // DA28 — ordem das travas: obrigação, depois parcela (a de
            // editar()). A liquidação pode dividir a parcela e criar outra na
            // mesma conta, o que é uma edição da conta; com a ordem contrária
            // entraria em impasse com editar() da mesma parcela. Dentro da
            // trava, pago_em é relido: duas liquidações da mesma parcela nunca
            // processam duas vezes (a 1ª que pega a trava vence).
            ObrigacaoFinanceira::where('id', $forma->obrigacao_financeira_id)->lockForUpdate()->firstOrFail();
            $forma = FormaPagamento::where('id', $forma->id)->lockForUpdate()->firstOrFail();
            if ($forma->pago_em !== null || ($chaveDoPedido !== null && $this->pagamentoDoPedido($forma, $fazendaId, $chaveDoPedido))) {
                return $this->jaLiquidada($forma, $fazendaId);
            }
            // DE9: a trava da parcela confere o estado: a cancelada não se paga (outro pedido pode tê-la cancelado).
            $this->recusarSeCancelada($forma, $horario);

            // O dia do pagamento (e o da venda ou da compra da troca, que nasce no mesmo dia); a hora de parede é a de agora (DAr11).
            $agora = $horario->agora();
            $hoje = $pagoEm ?? substr($agora, 0, 10);
            $agoraDoPagamento = $hoje.substr($agora, 10);
            // O número do pagamento (DE9): quantas vezes a parcela foi paga, contando este.
            $numero = (int) $forma->numero_pagamento + 1;
            $valorEmReais = $forma->unidade === 'arroba'
                ? round((float) $forma->valor * $cotacaoArroba, 2)
                : (float) $forma->valor;

            $dados = [
                'pago_em' => $hoje,
                'numero_pagamento' => $numero,
                'meio_liquidacao' => $meio,
                'valor_liquidado_reais' => $valorEmReais,
            ];
            if ($forma->unidade === 'arroba') {
                $dados['cotacao_arroba_na_liquidacao'] = $cotacaoArroba;
            }

            $payload = [
                'tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $forma->id,
                'obrigacao_financeira_id' => $forma->obrigacao_financeira_id, 'fazenda_id' => $fazendaId,
                'meio' => $meio,
                // LC12: o pagamento no evento: a Carteira lança este pagamento, nunca o estado de depois de um desfazer.
                'numero_pagamento' => $numero, 'pago_em' => $hoje,
                // LC14 (padrão da LSV4): a chave do pedido fica no evento, mesmo com o pagamento desfeito depois.
                'chave_do_pedido' => $chaveDoPedido,
            ];

            if ($meio === 'especie') {
                $x = $valorEmReais;
                $v = $valorAnimal ?? $x;
                $diferenca = round($v - $x, 2);
                $this->validarAcertoDaDiferenca($diferenca, $x, $v, $acertoDiferenca, $vencimentoDiferenca);
                $quitado = min($x, $v);

                $dados['valor_liquidado_reais'] = $quitado;
                $dados['valor_troca'] = $v;
                $nomeDaTroca = "Troca: {$forma->nome}";
                $nomeDaDiferenca = "Diferença da troca: {$forma->nome}";
                $acertadaAgora = $acertoDiferenca === 'dinheiro';

                // A parcela da diferença, onde ela mora: V maior, na conta da
                // venda/compra do animal; V menor, na conta da própria parcela.
                $parcelasDoNegocio = [['nome' => $nomeDaTroca, 'valor' => $quitado, 'vencimento' => $hoje, 'pago' => true]];
                if ($diferenca > 0) {
                    $parcelasDoNegocio[] = [
                        'nome' => $nomeDaDiferenca, 'valor' => $diferenca, 'pago' => $acertadaAgora,
                        'vencimento' => $acertadaAgora ? $hoje : $vencimentoDiferenca,
                        'meio' => $acertadaAgora ? 'dinheiro' : null, 'diferenca_de_forma_pagamento_id' => $forma->id,
                        'diferenca_do_pagamento' => $numero,
                    ];
                }

                if ($direcao === 'a_pagar') {
                    $venda = $this->entregarAnimal($usuarioId, $forma, $numero, $fazendaId, $animalId, $v, $agoraDoPagamento, $parcelasDoNegocio, $horario);
                    $dados['animal_id'] = $animalId;
                    $payload['venda_id'] = $venda->id;
                    $direcaoDaDiferencaNoNegocio = 'a_receber';
                } else {
                    $compra = $this->receberAnimal($usuarioId, $forma, $numero, $fazendaId, $fornecedorGenerico, $v, $agoraDoPagamento, $parcelasDoNegocio, $horario);
                    $dados['animal_id'] = $compra['animais'][0]->id;
                    $payload['compra_id'] = $compra['compra']->id;
                    $direcaoDaDiferencaNoNegocio = 'a_pagar';
                }

                if ($diferenca < 0) {
                    // O animal vale menos: a parcela é dividida. Ela mantém o
                    // id (é ela que o animal quita); o histórico guarda o
                    // valor de antes, com quem liquidou.
                    FormaPagamentoHistorico::create([
                        'forma_pagamento_id' => $forma->id, 'nome' => $forma->nome, 'valor' => $forma->valor,
                        'unidade' => $forma->unidade, 'vencimento' => $forma->vencimento,
                        'alterado_em' => now(), 'alterado_por' => $usuarioId,
                    ]);
                    $dados['unidade'] = 'dinheiro';
                    $dados['valor'] = $v;

                    $resto = FormaPagamento::create([
                        'obrigacao_financeira_id' => $forma->obrigacao_financeira_id,
                        'nome' => $nomeDaDiferenca, 'unidade' => 'dinheiro', 'valor' => abs($diferenca),
                        'data' => $hoje, 'vencimento' => $acertadaAgora ? $hoje : $vencimentoDiferenca,
                        'pago_em' => $acertadaAgora ? $hoje : null,
                        'numero_pagamento' => $acertadaAgora ? 1 : 0,
                        'meio_liquidacao' => $acertadaAgora ? 'dinheiro' : null,
                        'valor_liquidado_reais' => $acertadaAgora ? abs($diferenca) : null,
                        'diferenca_de_forma_pagamento_id' => $forma->id,
                        'diferenca_do_pagamento' => $numero,
                    ]);
                    if ($acertadaAgora) {
                        $this->registrarEvento('forma_pagamento_liquidada', $fazendaId, "forma-pagamento-{$resto->id}", FormaPagamento::payloadDaLiquidacao($resto), $usuarioId);
                    }
                    $direcaoDaDiferenca = $direcao;
                } else {
                    $resto = FormaPagamento::where('diferenca_de_forma_pagamento_id', $forma->id)->where('diferenca_do_pagamento', $numero)->first();
                    $direcaoDaDiferenca = $direcaoDaDiferencaNoNegocio;
                }

                // DA29 — o registro da troca inteira no histórico (INV-013).
                $payload += [
                    'animal_id' => $dados['animal_id'], 'valor_troca' => $v, 'valor_quitado' => $quitado,
                    'diferenca_forma_pagamento_id' => $resto?->id,
                    'diferenca_valor' => $resto !== null ? abs($diferenca) : null,
                    'diferenca_direcao' => $resto !== null ? $direcaoDaDiferenca : null,
                    'acerto_diferenca' => $acertoDiferenca,
                ];
            }

            $forma->update($dados);

            // VERTICAL-FORMA-PAGAMENTO.md §4 — evento na mesma transação. DE9: a chave é a do pagamento número n.
            $this->registrarEvento('forma_pagamento_liquidada', $fazendaId, FormaPagamento::chaveDoPagamento($forma->id, $numero), FormaPagamento::payloadDaLiquidacao($forma->fresh(), $payload), $usuarioId);

            $forma = $forma->fresh();

            return ['ja_liquidada' => false, 'forma_pagamento' => $forma, 'troca' => $this->montarTroca($forma, $fazendaId)];
        });
    }

    /** DE9: a parcela cancelada (compra desfeita, venda anulada, diferença da troca desfeita) não se paga. */
    private function recusarSeCancelada(FormaPagamento $forma, HojeDaFazenda $horario, string $acao = 'se paga'): void
    {
        if ($forma->cancelada_em !== null) {
            throw new DomainException('Esta parcela foi cancelada em '.CarbonImmutable::createFromFormat('!Y-m-d', $horario->diaDe($forma->cancelada_em))->format('d/m/Y').' e não '.$acao.'.');
        }
    }

    /** DA25 — campos de troca que não dependem do valor da parcela. */
    private function validarCamposDaTroca(string $meio, ?float $valorAnimal, ?string $acerto, ?string $vencimento): void
    {
        if ($meio === 'dinheiro') {
            if ($valorAnimal !== null || $acerto !== null || $vencimento !== null) {
                throw new DomainException('Valor do animal e diferença só existem em liquidação com animal (meio=especie).');
            }

            return;
        }

        if ($valorAnimal !== null) {
            if ($valorAnimal <= 0) {
                throw new DomainException('O valor do animal na troca precisa ser maior que zero.');
            }
            if (abs($valorAnimal * 100 - round($valorAnimal * 100)) > 1e-6) {
                throw new DomainException('O valor do animal na troca aceita no máximo 2 casas decimais.');
            }
        }
        if ($acerto !== null && ! in_array($acerto, ['dinheiro', 'aberto'], true)) {
            throw new DomainException("O acerto da diferença precisa ser 'dinheiro' ou 'aberto' (recebido: {$acerto}).");
        }
        if ($vencimento !== null) {
            $data = DateTimeImmutable::createFromFormat('!Y-m-d', $vencimento);
            if ($data === false || $data->format('Y-m-d') !== $vencimento) {
                throw new DomainException('O vencimento da diferença precisa estar no formato AAAA-MM-DD.');
            }
        }
        if ($acerto === 'aberto' && $vencimento === null) {
            throw new DomainException('Diferença que fica em aberto precisa de vencimento.');
        }
        if ($acerto === 'dinheiro' && $vencimento !== null) {
            throw new DomainException('Diferença acertada agora em dinheiro não tem vencimento.');
        }
    }

    /** DA25 — a conferência que depende de X, depois da trava (X pode ter mudado por uma edição). */
    private function validarAcertoDaDiferenca(float $diferenca, float $x, float $v, ?string $acerto, ?string $vencimento): void
    {
        if ($diferenca != 0.0 && $acerto === null) {
            throw new DomainException(sprintf(
                'O animal vale R$ %s e a parcela R$ %s: diga se a diferença de R$ %s é acertada agora em dinheiro ou fica em aberto.',
                $this->reais($v), $this->reais($x), $this->reais(abs($diferenca))
            ));
        }
        if ($diferenca == 0.0 && ($acerto !== null || $vencimento !== null)) {
            throw new DomainException('O animal vale o mesmo que a parcela: não há diferença para acertar.');
        }
    }

    private function reais(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }

    /** O pagamento que já nasceu deste pedido (LC14, padrão da LSV4): o evento guarda a `chave_do_pedido`, mesmo com o pagamento desfeito depois. */
    private function pagamentoDoPedido(FormaPagamento $forma, int $fazendaId, string $chaveDoPedido): bool
    {
        return EventoDominio::where('fazenda_id', $fazendaId)->where('tipo', 'forma_pagamento_liquidada')->where('payload->forma_pagamento_id', (int) $forma->id)->get()
            ->contains(fn (EventoDominio $e) => (int) ($e->payload['forma_pagamento_id'] ?? 0) === (int) $forma->id && ($e->payload['chave_do_pedido'] ?? null) === $chaveDoPedido);
    }

    /** @return array{ja_liquidada: bool, forma_pagamento: FormaPagamento, troca: ?array} */
    private function jaLiquidada(FormaPagamento $forma, int $fazendaId): array
    {
        return ['ja_liquidada' => true, 'forma_pagamento' => $forma, 'troca' => $this->montarTroca($forma, $fazendaId)];
    }

    /**
     * DA25 — a troca remontada do que foi gravado (a primeira resposta e o
     * reenvio saem iguais): valor_troca na parcela, a venda/compra pela
     * chave, a diferença pela coluna de ligação.
     */
    private function montarTroca(FormaPagamento $forma, int $fazendaId): ?array
    {
        if ($forma->meio_liquidacao !== 'especie') {
            return null;
        }

        $numero = (int) $forma->numero_pagamento;
        $venda = Venda::where('fazenda_id', $fazendaId)->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($forma->id, $numero, ':especie'))->first();
        $compra = Compra::where('fazenda_id', $fazendaId)->where('chave_idempotencia', FormaPagamento::chaveDoPagamento($forma->id, $numero, ':recebimento'))->first();
        $diferenca = FormaPagamento::with('obrigacaoFinanceira')->where('diferenca_de_forma_pagamento_id', $forma->id)->where('diferenca_do_pagamento', $numero)->first();

        return [
            'valor_animal' => number_format((float) $forma->valor_troca, 2, '.', ''),
            'valor_quitado' => number_format((float) $forma->valor_liquidado_reais, 2, '.', ''),
            'venda_id' => $venda?->id,
            'compra_id' => $compra?->id,
            'diferenca' => $diferenca === null ? null : [
                'forma_pagamento_id' => $diferenca->id,
                'nome' => $diferenca->nome,
                'direcao' => $diferenca->obrigacaoFinanceira->direcao,
                'valor' => number_format((float) $diferenca->valor, 2, '.', ''),
                'vencimento' => $diferenca->vencimento->toDateString(),
                'pago_em' => $diferenca->pago_em?->toDateString(),
            ],
        ];
    }

    /**
     * DA8 — conta a pagar paga com animal: o animal sai como uma Venda pelo
     * valor da troca (custo, fiscal, lote e venda_animal vêm do
     * VendaService, INV-003), com as parcelas da DA24. Roda dentro da
     * transação da liquidação, depois da trava da parcela; o VendaService
     * trava o animal e o lote.
     */
    private function entregarAnimal(int $usuarioId, FormaPagamento $forma, int $numero, int $fazendaId, int $animalId, float $valorDaTroca, string $data, array $parcelas, HojeDaFazenda $horario): Venda
    {
        $resultado = app(VendaService::class)->registrar(
            $usuarioId,
            $fazendaId,
            [$animalId],
            $valorDaTroca,
            $data,
            FormaPagamento::chaveDoPagamento($forma->id, $numero, ':especie'),
            $parcelas,
            $horario,
            // PL6 = A: no pagamento com animal não há dinheiro de onde descontar o imposto.
            quemPagaImposto: 'vendedor'
        );

        if ($resultado['reenvio_detectado']) {
            app(VendaService::class)->garantirVendaDaOperacao($resultado['venda'], [$animalId], $valorDaTroca);
        }

        return $resultado['venda'];
    }

    /**
     * DA8b — conta a receber paga com animal: o animal entra como uma Compra,
     * com o fornecedor genérico (provisório até a decisão E1 da etapa 2). O
     * animal nasce sem lote, com custo = valor da troca; a compra já nasce
     * com as parcelas da DA24.
     */
    private function receberAnimal(int $usuarioId, FormaPagamento $forma, int $numero, int $fazendaId, Fornecedor $fornecedor, float $valorDaTroca, string $data, array $parcelas, HojeDaFazenda $horario): array
    {
        $resultado = app(CompraService::class)->registrar(
            $usuarioId,
            $fazendaId,
            $fornecedor->id,
            [$valorDaTroca],
            $data,
            FormaPagamento::chaveDoPagamento($forma->id, $numero, ':recebimento'),
            $parcelas,
            $horario
        );

        if ($resultado['reenvio_detectado'] && round((float) $resultado['compra']->valor_total, 2) !== round($valorDaTroca, 2)) {
            throw new DomainException('A chave de reenvio já pertence a outra compra: nenhum efeito aplicado.');
        }

        return $resultado;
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
        $forma = FormaPagamento::with('obrigacaoFinanceira')->find($formaPagamentoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $forma?->obrigacaoFinanceira->fazenda_id);
        $fazendaId = $forma->obrigacaoFinanceira->fazenda_id;

        if (array_key_exists('valor', $novosDados) && (! is_numeric($novosDados['valor']) || (float) $novosDados['valor'] <= 0)) {
            throw new DomainException('O valor da Forma de Pagamento precisa ser maior que zero.');
        }

        $horario = HojeDaFazenda::de($fazendaId);

        return DB::transaction(function () use ($forma, $usuarioId, $novosDados, $horario) {
            $obrigacao = ObrigacaoFinanceira::where('id', $forma->obrigacao_financeira_id)->lockForUpdate()->firstOrFail();
            $forma = FormaPagamento::where('id', $forma->id)->lockForUpdate()->firstOrFail();

            if ($forma->pago_em !== null) {
                throw new DomainException('Forma de Pagamento já liquidada não pode ser editada — o histórico real da liquidação é definitivo.');
            }
            $this->recusarSeCancelada($forma, $horario, 'se edita');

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
            $this->completarDiferenca($forma, $horario);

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
    private function completarDiferenca(FormaPagamento $editada, HojeDaFazenda $horario): void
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
            'data' => $horario->dia(),
            'vencimento' => $editada->vencimento,
            'pago_em' => null,
        ]);
    }
}
