<?php

namespace App\Support\Rebanho;

use App\Models\Animal;
use App\Support\RotuloDoAnimal;
use DomainException;

/**
 * Quem pode ser a mãe de um parto (DPA2, INV-073), no Nascimento e na correção da mãe. Recebe a linha já travada da mãe e recusa,
 * nesta ordem: a "a sexar", o macho e a bezerra (a categoria de hoje; a idade no dia do parto fica com a DN1). Só lê.
 */
final class MaeDoParto
{
    public static function conferir(object $mae): void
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
    }
}
