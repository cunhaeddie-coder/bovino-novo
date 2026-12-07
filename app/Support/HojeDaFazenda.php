<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * O "hoje da fazenda" (DAr9, 07/12/2026). O app e o servidor ficam em UTC (os horários
 * gravados são instantes), mas as travas de "não pode ser depois de hoje", os "há N dias"
 * e as contas que nascem no servidor falam do dia da fazenda: depois das 21h de Brasília o
 * dia de UTC já é o seguinte. Um fuso só para todas as fazendas por enquanto
 * (`config('app.fuso_da_fazenda')`, São Paulo).
 *
 * Nunca comparar nem contar dias entre um Carbon de São Paulo e um de UTC: as 3 horas de
 * diferença mudam a conta. Por isso `dia()` devolve o dia à meia-noite UTC, igual ao que o
 * Eloquent lê de uma coluna DATE.
 */
class HojeDaFazenda
{
    /** O dia de hoje na fazenda, "AAAA-MM-DD". */
    public static function data(): string
    {
        return now(config('app.fuso_da_fazenda'))->format('Y-m-d');
    }

    /** O mesmo dia, à meia-noite UTC (como as colunas DATE lidas pelo Eloquent). */
    public static function dia(): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', self::data(), 'UTC');
    }
}
