<?php

namespace App\Services;

use App\Models\Desfazer;
use App\Support\HojeDaFazenda;

/**
 * E4-A1.12 (DE9): o histórico de pagamentos desfeitos de cada parcela, lido de `desfazeres` (tipo `pagamento`). A API
 * entrega os dados; o site monta a linha ("Paga em 05/12/2026 · pagamento desfeito em 08/12/2026 por Bruno Costa").
 */
class PagamentosDesfeitos
{
    /**
     * @param  array<int, int>  $formaIds
     * @return array<int, list<array{ocorrencia:int,pago_em:?string,valor_em_reais:string,em:string,por:?string}>> forma_pagamento_id => pagamentos desfeitos, do 1º ao último
     */
    public function das(int $fazendaId, array $formaIds): array
    {
        if ($formaIds === []) {
            return [];
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $resultado = [];
        foreach (Desfazer::where('fazenda_id', $fazendaId)->where('tipo', 'pagamento')->whereIn('registro_id', $formaIds)
            ->with('usuario:id,nome')->orderBy('ocorrencia')->orderBy('id')->get() as $d) {
            $resultado[(int) $d->registro_id][] = [
                'ocorrencia' => (int) $d->ocorrencia,
                'pago_em' => $d->detalhe['pago_em'] ?? null,
                'valor_em_reais' => number_format((float) ($d->detalhe['valor_em_reais'] ?? 0), 2, '.', ''),
                'em' => $hoje->diaDe($d->created_at),
                'por' => $d->usuario?->nome,
            ];
        }

        return $resultado;
    }
}
