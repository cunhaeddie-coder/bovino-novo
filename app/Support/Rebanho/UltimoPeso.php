<?php

namespace App\Support\Rebanho;

use Illuminate\Support\Facades\DB;

/**
 * O último peso de cada animal (LP10), numa consulta só para muitos animais (sem N+1): a pesagem não desfeita de maior dia e, no
 * mesmo dia, de maior id (a registrada por último, e não a da hora; LP37). A de sessão desfeita não conta (LP6). Só lê.
 */
final class UltimoPeso
{
    /**
     * @param  array<int, int>  $animalIds
     * @return array<int, array{peso: float, dia: string, media: bool}>
     */
    public static function de(array $animalIds): array
    {
        $animalIds = array_values(array_unique(array_map('intval', $animalIds)));
        if ($animalIds === []) {
            return [];
        }

        $resultado = [];
        foreach (array_chunk($animalIds, 5000) as $parte) {
            $marcas = implode(',', array_fill(0, count($parte), '?'));
            $linhas = DB::select(
                "select animal_id, peso, data_pesagem, media from (
                    select p.animal_id, p.peso, p.data_pesagem, p.media,
                        row_number() over (partition by p.animal_id order by date(p.data_pesagem) desc, p.id desc) as ordem
                    from pesagens p
                    where p.animal_id in ({$marcas})
                      and not exists (select 1 from desfazeres d where d.tipo = 'sessao_pesagem' and d.registro_id = p.sessao_pesagem_id)
                ) ultimas where ordem = 1",
                $parte
            );
            foreach ($linhas as $l) {
                $resultado[(int) $l->animal_id] = ['peso' => (float) $l->peso, 'dia' => substr((string) $l->data_pesagem, 0, 10), 'media' => (bool) $l->media];
            }
        }

        return $resultado;
    }
}
