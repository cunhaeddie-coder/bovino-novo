<?php

namespace App\Support;

use App\Models\Animal;

/**
 * DAc8: o animal inteiro nas leituras (saúde, cio, prenhez, ficha). O nome que
 * a tela mostra ("Mimosa · Vaca nº 14 · Nelore") é montado no site.
 */
class ResumoDoAnimal
{
    public static function de(Animal $animal): array
    {
        return [
            'id' => $animal->id,
            'nome' => $animal->nome,
            'sexo' => $animal->sexo,
            'categoria' => $animal->categoria,
            'raca' => $animal->raca,
            'status' => $animal->status,
            'funcao_reprodutiva' => $animal->funcao_reprodutiva,
        ];
    }
}
