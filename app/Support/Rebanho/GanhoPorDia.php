<?php

namespace App\Support\Rebanho;

use Illuminate\Support\Carbon;

/**
 * O ganho por dia (LP9), uma regra num lugar só: `(peso − peso anterior) / dias entre os dois`, com 2 casas. Só lê e só calcula:
 * nada é guardado. O anterior é a última pesagem não desfeita do animal num dia ANTERIOR (quem chama a acha); o do mesmo dia, ou de
 * depois, não conta. `ganho_media` é verdadeiro quando uma das duas pesagens é média (INV-021). O site repete a conta só na tela
 * do curral (`lib/pesagem.ts`), com os mesmos casos de teste.
 */
final class GanhoPorDia
{
    /**
     * @param  array{peso: float|int|string, dia: string, media: bool}  $atual
     * @param  array{peso: float|int|string, dia: string, media: bool}|null  $anterior
     * @return array{ganho: ?float, ganho_media: bool}
     */
    public static function calcular(array $atual, ?array $anterior): array
    {
        if ($anterior === null) {
            return ['ganho' => null, 'ganho_media' => false];
        }

        $dias = Carbon::createFromFormat('!Y-m-d', substr((string) $atual['dia'], 0, 10), 'UTC')
            ->diffInDays(Carbon::createFromFormat('!Y-m-d', substr((string) $anterior['dia'], 0, 10), 'UTC'), false);
        // diffInDays(outro, false) é o de `outro` menos o de `this`: negativo quando o anterior é de antes.
        $dias = -(int) round($dias);
        if ($dias < 1) {
            return ['ganho' => null, 'ganho_media' => false];
        }

        return [
            'ganho' => round(((float) $atual['peso'] - (float) $anterior['peso']) / $dias, 2),
            'ganho_media' => (bool) $atual['media'] || (bool) $anterior['media'],
        ];
    }
}
