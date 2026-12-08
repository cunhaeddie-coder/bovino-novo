<?php

namespace App\Services;

use App\Models\CompraInsumo;
use App\Models\CompraInsumoDesfeita;
use App\Models\CompraInsumoItem;
use App\Models\FormaPagamento;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * DAc4 (acertos da etapa 2): desfazer a compra de insumo lançada por engano.
 * Desfaz a compra inteira; a compra original não muda (INV-026): o desfazer é
 * um fato novo. O valor volta como recebido na data da compra (P2).
 *
 * Ordem das travas: a compra (a primeira consulta), depois os insumos dela em
 * ordem de id.
 */
class DesfazerCompraInsumoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfeita: CompraInsumoDesfeita, compra: CompraInsumo} */
    public function desfazer(int $usuarioId, int $fazendaId, int $compraInsumoId, string $chaveIdempotencia): array
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'desfeita' => $existente, 'compra' => $existente->compraInsumo];
        }

        // O horário da fazenda (DAr13) é leitura comum: lido aqui, fora da transação, antes das travas.
        $hoje = HojeDaFazenda::de($fazendaId);

        // Sob REPEATABLE READ, a primeira leitura comum de uma transação fixa a foto do
        // banco. Os insumos da compra são lidos fora da transação (os itens de uma
        // compra não mudam) para travá-los antes de qualquer leitura comum: assim a busca
        // do valor de referência, mais abaixo, enxerga a compra nova que outra tela
        // gravou enquanto esperávamos a trava (D3 do spike 007: sem isto, o desfazer
        // devolvia ao insumo o valor da compra antiga). Travar os itens ou a desfeita
        // em vez disso trava intervalos de índice e dá deadlock com a compra nova.
        $insumoIds = CompraInsumoItem::where('compra_insumo_id', $compraInsumoId)
            ->whereIn('compra_insumo_id', CompraInsumo::where('fazenda_id', $fazendaId)->select('id'))
            ->orderBy('insumo_id')->pluck('insumo_id')->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $compraInsumoId, $chaveIdempotencia, $insumoIds, $hoje) {
                $compra = CompraInsumo::where('id', $compraInsumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $compra) {
                    throw new DomainException('Compra de insumo não encontrada.');
                }

                $insumos = [];
                foreach ($insumoIds as $insumoId) {
                    $insumos[$insumoId] = Insumo::where('id', $insumoId)->lockForUpdate()->firstOrFail();
                }

                // Com a compra travada, ninguém mais a desfaz: estas leituras comuns, depois
                // da trava dos insumos, já veem o último commit.
                $jaDesfeita = CompraInsumoDesfeita::where('compra_insumo_id', $compra->id)->first();
                if ($jaDesfeita) {
                    throw new DomainException('Esta compra já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $itens = $compra->itens()->orderBy('insumo_id')->get();

                // INV-035: o que já foi usado não volta ao estoque.
                foreach ($itens as $item) {
                    $insumo = $insumos[$item->insumo_id];
                    if ((float) $insumo->quantidade < (float) $item->quantidade) {
                        throw new DomainException(
                            "Não dá para desfazer: o insumo {$insumo->nome} tem ".UnidadeDoInsumo::quantidade($insumo->quantidade, $insumo->unidade)
                            .' no estoque e esta compra trouxe '.UnidadeDoInsumo::numero($item->quantidade).'. O que já foi usado não volta ao estoque.'
                        );
                    }
                }

                foreach ($itens as $item) {
                    $insumo = $insumos[$item->insumo_id];
                    $insumo->quantidade = (float) $insumo->quantidade - (float) $item->quantidade;
                    $insumo->valor_referencia = $this->valorDaCompraMaisRecente($insumo->id, $compra->id);
                    $insumo->save();
                }

                $desfeita = CompraInsumoDesfeita::create([
                    'fazenda_id' => $fazendaId,
                    'compra_insumo_id' => $compra->id,
                    'usuario_id' => $usuarioId,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $valor = (float) $compra->valor_total;
                $obrigacao = ObrigacaoFinanceira::create([
                    'fazenda_id' => $fazendaId,
                    'compra_insumo_desfeita_id' => $desfeita->id,
                    'direcao' => 'a_receber',
                    'valor' => $valor,
                ]);

                $this->criarFormaPagamentoAVista($obrigacao, $valor, $compra->data_compra->format('Y-m-d'));

                $this->registrarEvento('compra_insumo_desfeita', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'compra_insumo_desfeita', 'compra_insumo_id' => $compra->id,
                    'compra_insumo_desfeita_id' => $desfeita->id, 'fazenda_id' => $fazendaId,
                    'valor' => $valor,
                    'itens' => $itens->map(fn ($i) => ['insumo_id' => $i->insumo_id, 'quantidade' => (float) $i->quantidade])->all(),
                ]);

                return ['reenvio_detectado' => false, 'desfeita' => $desfeita, 'compra' => $compra];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'desfeita' => $existente, 'compra' => $existente->compraInsumo];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave): ?CompraInsumoDesfeita
    {
        return CompraInsumoDesfeita::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    /** O valor unitário da compra mais recente do insumo que não esteja desfeita (nem seja esta), ou 0. */
    private function valorDaCompraMaisRecente(int $insumoId, int $compraDesfeitaId): float
    {
        $valor = DB::table('compra_insumo_itens as i')
            ->join('compras_insumo as c', 'c.id', '=', 'i.compra_insumo_id')
            ->leftJoin('compras_insumo_desfeitas as d', 'd.compra_insumo_id', '=', 'c.id')
            ->where('i.insumo_id', $insumoId)
            ->where('c.id', '!=', $compraDesfeitaId)
            ->whereNull('d.id')
            ->orderByDesc('c.data_compra')
            ->orderByDesc('c.id')
            ->value('i.valor_unitario');

        return $valor === null ? 0.0 : (float) $valor;
    }

    // Mesmo caminho da compra: à vista nasce já paga e emite forma_pagamento_liquidada.
    private function criarFormaPagamentoAVista(ObrigacaoFinanceira $obrigacao, float $valor, string $data): FormaPagamento
    {
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id,
            'nome' => 'à vista',
            'unidade' => 'dinheiro',
            'valor' => $valor,
            'data' => $data,
            'vencimento' => $data,
            'pago_em' => $data,
            'valor_liquidado_reais' => $valor,
        ]);

        $this->registrarEvento('forma_pagamento_liquidada', $obrigacao->fazenda_id, "forma-pagamento-{$forma->id}", [
            'tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $forma->id,
            'obrigacao_financeira_id' => $obrigacao->id, 'fazenda_id' => $obrigacao->fazenda_id,
        ]);

        return $forma;
    }
}
