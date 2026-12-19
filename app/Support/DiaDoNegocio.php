<?php

namespace App\Support;

use DomainException;
use Illuminate\Support\Carbon;

/**
 * O dia que o produtor escolhe para um negócio (DE8, desenho 4): "Concluída em", "Saíram em", a data da emissão e a da separação.
 * Não pode ser depois de hoje (INV-008) nem antes do fato de que depende. As frases são as do desenho 4. Só confere e devolve o dia
 * (AAAA-MM-DD); nada é gravado.
 */
final class DiaDoNegocio
{
    /** Aceita "AAAA-MM-DD" ou "AAAA-MM-DD HH:MM:SS" e devolve o dia. */
    public static function ler(string $texto): string
    {
        $texto = trim($texto);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?: \d{2}:\d{2}:\d{2})?$/', $texto, $m) !== 1
            || Carbon::createFromFormat('!Y-m-d', $m[1])->format('Y-m-d') !== $m[1]) {
            throw new DomainException('Informe a data.');
        }

        return $m[1];
    }

    /**
     * @param  ?array{0: string, 1: string}  $naoAntesDe  [o dia do fato, "da emissão da GTA" ou "da separação"]
     */
    public static function conferir(string $dia, HojeDaFazenda $hoje, ?array $naoAntesDe = null): string
    {
        $dia = self::ler($dia);
        if ($dia > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }
        if ($naoAntesDe !== null) {
            $limite = substr($naoAntesDe[0], 0, 10);
            if ($dia < $limite) {
                throw new DomainException("A data não pode ser antes {$naoAntesDe[1]} (".Carbon::createFromFormat('!Y-m-d', $limite)->format('d/m/Y').').');
            }
        }

        return $dia;
    }
}
