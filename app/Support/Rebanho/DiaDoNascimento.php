<?php

namespace App\Support\Rebanho;

use Illuminate\Support\Facades\DB;

/**
 * O dia do nascimento da cria: o `data_entrada` da raiz da cadeia de transferências dela. A cria que veio por transferência tem
 * `data_entrada` = o dia da transferência (INV-072), que nunca é o do parto. Só lê.
 */
final class DiaDoNascimento
{
    /**
     * O dia do nascimento (PT1.01, PT1.02) de cada animal: o próprio, quando não é destino de transferência; senão, o do animal de origem,
     * seguindo `transferencia_animal` (destino para origem) uma consulta por nível. A raiz sem data não dá dia (nunca o da transferência).
     *
     * @param  list<int>  $ids
     * @return array<int, string> animal => AAAA-MM-DD (só os que têm raiz com data)
     */
    public static function dasCrias(array $ids): array
    {
        $raizDe = [];
        $atuais = array_combine($ids, $ids);
        $vistos = [];
        for ($nivel = 0; $atuais !== [] && $nivel < 50; $nivel++) {
            $origemDe = [];
            foreach (array_chunk(array_values(array_unique($atuais)), 1000) as $parte) {
                foreach (DB::table('transferencia_animal')->whereIn('animal_destino_id', $parte)->orderBy('id')->get(['animal_destino_id', 'animal_origem_id']) as $l) {
                    $origemDe[(int) $l->animal_destino_id] = (int) $l->animal_origem_id;
                }
            }
            $proximos = [];
            foreach ($atuais as $filhote => $atual) {
                $origem = $origemDe[$atual] ?? null;
                if ($origem === null || isset($vistos[$filhote][$origem])) {
                    $raizDe[$filhote] = $origem === null ? $atual : null; // sem destino: é a raiz; ciclo: sem dia

                    continue;
                }
                $vistos[$filhote][$origem] = true;
                $proximos[$filhote] = $origem;
            }
            $atuais = $proximos;
        }

        $raizes = array_values(array_unique(array_filter($raizDe)));
        $dataDaRaiz = [];
        foreach (array_chunk($raizes, 1000) as $parte) {
            foreach (DB::table('animais')->whereIn('id', $parte)->whereNotNull('data_entrada')->get(['id', 'data_entrada']) as $r) {
                $dataDaRaiz[(int) $r->id] = substr((string) $r->data_entrada, 0, 10);
            }
        }

        $dias = [];
        foreach ($raizDe as $filhote => $raiz) {
            if ($raiz !== null && isset($dataDaRaiz[$raiz])) {
                $dias[$filhote] = $dataDaRaiz[$raiz];
            }
        }

        return $dias;
    }
}
