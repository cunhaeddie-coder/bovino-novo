<?php

namespace App\Services;

use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;

/**
 * DAc9 (B13) — leitura de "Pagos e recebidos" da fazenda: as formas de
 * pagamento já pagas das obrigações da fazenda, do mais novo ao mais antigo.
 * A venda corrigida vale uma vez, pela versão atual (V1, a mesma regra do
 * LancamentoService na Carteira); os totais são a soma dos itens.
 */
class PagosERecebidos
{
    /** @return array{itens: array<int, array<string, mixed>>, total_pago: string, total_recebido: string} */
    public function ler(int $fazendaId): array
    {
        $formas = FormaPagamento::query()
            ->with(['obrigacaoFinanceira.venda.original', 'obrigacaoFinanceira.venda.animais', 'obrigacaoFinanceira.compra.fornecedor', 'obrigacaoFinanceira.compra.itens', 'obrigacaoFinanceira.compraInsumo.fornecedor', 'obrigacaoFinanceira.compraInsumo.desfeita', 'obrigacaoFinanceira.compraInsumo.itens', 'obrigacaoFinanceira.compraInsumoDesfeita.compraInsumo.fornecedor'])
            ->whereNotNull('pago_em')
            ->whereHas('obrigacaoFinanceira', function ($obrigacao) use ($fazendaId) {
                $obrigacao->where('fazenda_id', $fazendaId)
                    // V1: a versão substituída de uma venda fica de fora.
                    ->where(fn ($q) => $q->whereNull('venda_id')->orWhereHas('venda', fn ($venda) => $venda->atuais()));
            })
            ->orderByDesc('pago_em')
            ->orderByDesc('id')
            ->get();

        $itens = $formas->map(fn (FormaPagamento $forma) => $this->item($forma))->values();

        $soma = fn (string $direcao) => number_format(round((float) $itens->where('direcao', $direcao)->sum(fn ($i) => (float) $i['valor']), 2), 2, '.', '');

        return [
            'itens' => $itens->all(),
            'total_pago' => $soma('pago'),
            'total_recebido' => $soma('recebido'),
        ];
    }

    /** @return array<string, mixed> */
    private function item(FormaPagamento $forma): array
    {
        $obrigacao = $forma->obrigacaoFinanceira;

        return [
            'forma_pagamento_id' => $forma->id,
            'data' => $forma->pago_em->toDateString(),
            'direcao' => $obrigacao->direcao === 'a_receber' ? 'recebido' : 'pago',
            'valor' => number_format((float) $forma->valor_liquidado_reais, 2, '.', ''),
            'meio' => $forma->meio_liquidacao === 'especie' ? 'animal' : 'dinheiro',
            'animal_id' => $forma->meio_liquidacao === 'especie' ? $forma->animal_id : null,
            'nome' => $forma->nome,
            'origem' => $this->origem($obrigacao),
        ];
    }

    /** @return array<string, mixed> */
    private function origem(ObrigacaoFinanceira $obrigacao): array
    {
        $base = ['id' => null, 'outra_parte' => null, 'corrigida' => false, 'desfeita' => false, 'animais' => null];

        return match (true) {
            $obrigacao->venda_id !== null => ['tipo' => 'venda', 'id' => $obrigacao->venda_id, 'corrigida' => $obrigacao->venda->venda_original_id !== null, 'animais' => $obrigacao->venda->animais->count()] + $base,
            $obrigacao->compra_id !== null => ['tipo' => 'compra', 'id' => $obrigacao->compra_id, 'outra_parte' => $obrigacao->compra->fornecedor?->nome, 'animais' => $obrigacao->compra->itens->count()] + $base,
            $obrigacao->compra_insumo_id !== null => ['tipo' => 'compra_insumo', 'id' => $obrigacao->compra_insumo_id, 'outra_parte' => $obrigacao->compraInsumo->fornecedor?->nome, 'desfeita' => $obrigacao->compraInsumo->desfeita !== null] + $base,
            $obrigacao->compra_insumo_desfeita_id !== null => ['tipo' => 'compra_insumo_desfeita', 'id' => $obrigacao->compra_insumo_desfeita_id, 'outra_parte' => $obrigacao->compraInsumoDesfeita->compraInsumo->fornecedor?->nome] + $base,
            $obrigacao->folha_pagamento_id !== null => ['tipo' => 'folha', 'id' => $obrigacao->folha_pagamento_id] + $base,
            $obrigacao->parcela_arrendamento_id !== null => ['tipo' => 'arrendamento', 'id' => $obrigacao->parcela_arrendamento_id] + $base,
            $obrigacao->ordem_frete_id !== null => ['tipo' => 'frete', 'id' => $obrigacao->ordem_frete_id] + $base,
            default => ['tipo' => 'acerto', 'id' => $obrigacao->item_acerto_rescisao_id] + $base,
        };
    }
}
