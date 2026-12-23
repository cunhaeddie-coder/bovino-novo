<?php

namespace App\Services;

use App\Models\ObrigacaoFinanceira;

/**
 * DAr10 — de onde veio uma conta (venda, compra, insumo, folha...): o mesmo
 * formato em "Pagos e recebidos" e nas contas pendentes.
 */
class OrigemDaConta
{
    /** Relações da forma de pagamento que `de()` lê (para o `with`, sem N+1). */
    public const RELACOES = ['obrigacaoFinanceira.venda.original', 'obrigacaoFinanceira.venda.animais', 'obrigacaoFinanceira.compra.fornecedor', 'obrigacaoFinanceira.compra.itens', 'obrigacaoFinanceira.compra.desfeita', 'obrigacaoFinanceira.desfazer.compra.fornecedor', 'obrigacaoFinanceira.compraInsumo.fornecedor', 'obrigacaoFinanceira.compraInsumo.desfeita', 'obrigacaoFinanceira.compraInsumo.itens', 'obrigacaoFinanceira.compraInsumoDesfeita.compraInsumo.fornecedor', 'obrigacaoFinanceira.parcelaArrendamento.arrendamento.fornecedor', 'obrigacaoFinanceira.parcelaArrendamento.arrendamento.desfeita', 'obrigacaoFinanceira.ordemFrete.motorista.usuario'];

    /** @return array<string, mixed> */
    public function de(ObrigacaoFinanceira $obrigacao): array
    {
        $base = ['id' => null, 'outra_parte' => null, 'corrigida' => false, 'desfeita' => false, 'animais' => null, 'animal_ids' => null];

        $origem = match (true) {
            $obrigacao->venda_id !== null => ['tipo' => 'venda', 'id' => $obrigacao->venda_id, 'corrigida' => $obrigacao->venda->venda_original_id !== null, 'animais' => $obrigacao->venda->animais->count(), 'animal_ids' => $this->emOrdem($obrigacao->venda->animais->pluck('id'))] + $base,
            $obrigacao->compra_id !== null => ['tipo' => 'compra', 'id' => $obrigacao->compra_id, 'outra_parte' => $obrigacao->compra->fornecedor?->nome, 'animais' => $obrigacao->compra->itens->count(), 'animal_ids' => $this->emOrdem($obrigacao->compra->itens->pluck('animal_id')), 'desfeita' => $obrigacao->compra->desfeita !== null] + $base,
            // E4-A1.12 (LC1, DE11): o dinheiro que volta da compra desfeita (`desfazer_id`); o `id` é o da compra.
            $obrigacao->desfazer_id !== null => ['tipo' => 'compra_desfeita', 'id' => (int) $obrigacao->desfazer->registro_id, 'outra_parte' => $obrigacao->desfazer->compra?->fornecedor?->nome, 'animais' => count($obrigacao->desfazer->detalhe['animal_ids'] ?? []), 'animal_ids' => $this->emOrdem($obrigacao->desfazer->detalhe['animal_ids'] ?? [])] + $base,
            $obrigacao->compra_insumo_id !== null => ['tipo' => 'compra_insumo', 'id' => $obrigacao->compra_insumo_id, 'outra_parte' => $obrigacao->compraInsumo->fornecedor?->nome, 'desfeita' => $obrigacao->compraInsumo->desfeita !== null] + $base,
            $obrigacao->compra_insumo_desfeita_id !== null => ['tipo' => 'compra_insumo_desfeita', 'id' => $obrigacao->compra_insumo_desfeita_id, 'outra_parte' => $obrigacao->compraInsumoDesfeita->compraInsumo->fornecedor?->nome] + $base,
            $obrigacao->folha_pagamento_id !== null => ['tipo' => 'folha', 'id' => $obrigacao->folha_pagamento_id] + $base,
            // E4-A3.04 (PAc3): o `id` é o do contrato, como na compra e na venda (antes era o da parcela).
            $obrigacao->parcela_arrendamento_id !== null => ['tipo' => 'arrendamento', 'id' => $obrigacao->parcelaArrendamento->arrendamento_id, 'outra_parte' => $obrigacao->parcelaArrendamento->arrendamento->fornecedor?->nome, 'desfeita' => $obrigacao->parcelaArrendamento->arrendamento->desfeita !== null] + $base,
            // LFR9: o nome do motorista, como a venda diz o comprador; a comissão da plataforma nunca entra (INV-045).
            $obrigacao->ordem_frete_id !== null => ['tipo' => 'frete', 'id' => $obrigacao->ordem_frete_id, 'outra_parte' => $obrigacao->ordemFrete->motorista?->usuario?->nome] + $base,
            default => ['tipo' => 'acerto', 'id' => $obrigacao->item_acerto_rescisao_id] + $base,
        };

        // DQ11: a conta do imposto da compra se distingue da conta da própria compra.
        return $obrigacao->imposto ? $origem + ['imposto' => true] : $origem;
    }

    /**
     * E4-A2c.02 (DE22, FG2 = B): os números dos animais, em ordem (o "nº" da tela).
     *
     * @return list<int>
     */
    private function emOrdem(iterable $ids): array
    {
        $lista = array_map('intval', collect($ids)->all());
        sort($lista);

        return $lista;
    }
}
