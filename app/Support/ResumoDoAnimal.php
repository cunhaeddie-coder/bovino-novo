<?php

namespace App\Support;

use App\Models\Animal;

/**
 * DAc8: o animal inteiro nas leituras (saúde, cio, prenhez, ficha). O nome que
 * a tela mostra ("Mimosa · Vaca nº 14 · Nelore") é montado no site. DAp9: leva o piquete
 * (o último, se o animal saiu); quem monta uma lista carrega `piquete:id,nome`
 * antes, para não haver uma consulta por animal.
 */
class ResumoDoAnimal
{
    public static function de(Animal $animal): array
    {
        return [
            'id' => $animal->id,
            'nome' => $animal->nome,
            'identificacao' => $animal->identificacao,
            'sexo' => $animal->sexo,
            'categoria' => $animal->categoria,
            'raca' => $animal->raca,
            'status' => $animal->status,
            'funcao_reprodutiva' => $animal->funcao_reprodutiva,
            'piquete' => $animal->piquete ? ['id' => $animal->piquete->id, 'nome' => $animal->piquete->nome] : null,
        ];
    }
}
