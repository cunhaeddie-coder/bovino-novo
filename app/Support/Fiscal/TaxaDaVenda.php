<?php

namespace App\Support\Fiscal;

use App\Models\TaxaDaVendaHistorico;

/**
 * A taxa da venda de um dia (IM1, DQ10): a linha do histórico com o maior `vale_a_partir_de` até o dia; no empate, a mais nova.
 * Sem linha, a taxa é 0 e o fiscal é premissa (quem chama decide). O dia é texto "AAAA-MM-DD", comparado como texto.
 */
final class TaxaDaVenda
{
    /**
     * `$atual`: leitura com trava compartilhada, para quem grava dentro de uma transação. A leitura comum, sob o REPEATABLE READ,
     * usaria a foto já tirada e não veria a taxa gravada enquanto a venda esperava a trava do Responsável Fiscal.
     */
    public static function em(int $fazendaId, string $dia, bool $atual = false): ?TaxaDaVendaHistorico
    {
        $consulta = TaxaDaVendaHistorico::where('fazenda_id', $fazendaId)
            ->where('vale_a_partir_de', '<=', substr($dia, 0, 10))
            ->orderByDesc('vale_a_partir_de')->orderByDesc('id');

        return ($atual ? $consulta->sharedLock() : $consulta)->first();
    }
}
