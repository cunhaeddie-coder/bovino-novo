<?php

namespace App\Support\Rebanho;

use App\Models\Animal;
use App\Support\RotuloDoAnimal;
use DomainException;

/**
 * Quem pode ser a mãe de um parto (DPA2, INV-073), no Nascimento e na correção da mãe. Recebe a linha já travada da mãe e recusa,
 * nesta ordem: a "a sexar", o macho, a bezerra (a categoria de hoje) e a que tinha menos de 15 meses no dia do parto (PA4; a idade
 * exata ou a estimada). Sem idade, vale só a categoria. Só lê.
 */
final class MaeDoParto
{
    public const IDADE_MINIMA_MESES = 15;

    /** @param  ?string  $dia  o dia do parto (AAAA-MM-DD); nulo quando não há parto a conferir */
    public static function conferir(object $mae, ?string $dia = null): void
    {
        if ($mae->sexo === Animal::SEXO_A_SEXAR) {
            throw new DomainException("Informe o sexo do nº {$mae->id} em Animais antes.");
        }
        if ($mae->sexo !== Animal::SEXO_FEMEA) {
            throw new DomainException(RotuloDoAnimal::de($mae->sexo, $mae->categoria, (int) $mae->id, true).' não pode ser a mãe: é macho.');
        }
        if ($mae->categoria === 'bezerro') {
            throw new DomainException(RotuloDoAnimal::de($mae->sexo, $mae->categoria, (int) $mae->id, true).' não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes.');
        }

        if ($dia === null) {
            return;
        }
        $idade = IdadeDoAnimal::de([(int) $mae->id], $dia)[(int) $mae->id];
        if ($idade !== null && $idade['meses'] < self::IDADE_MINIMA_MESES) {
            $quantos = $idade['meses'] === 1 ? '1 mês' : "{$idade['meses']} meses";
            if ($idade['estimada']) {
                $quantos = "cerca de {$quantos} (idade estimada)";
            }
            $br = substr($dia, 8, 2).'/'.substr($dia, 5, 2).'/'.substr($dia, 0, 4);

            throw new DomainException(RotuloDoAnimal::de($mae->sexo, $mae->categoria, (int) $mae->id, true)." não pode ser a mãe: tinha {$quantos} em {$br}. Uma vaca pare com 15 meses ou mais.");
        }
    }
}
