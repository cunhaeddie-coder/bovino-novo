<?php

namespace App\Services\Pastagem;

use Illuminate\Support\Facades\DB;

/**
 * A linha do tempo do piquete (DAp6): entradas e saídas lidas dos movimentos
 * não desfeitos e a saída da fazenda dos animais cujo último lugar era ele.
 * Só leitura; nada é guardado. O animal devolvido por correção volta a ser
 * ativo e a saída dele some sozinha.
 */
class LinhaDoTempoDoPiquete
{
    /**
     * @param  int[]  $piqueteIds
     * @return array<int, array{animais: int, vazio_desde: ?string, em_uso_desde: ?string, ja_recebeu: bool}>
     */
    public static function de(int $fazendaId, array $piqueteIds): array
    {
        if ($piqueteIds === []) {
            return [];
        }

        $entradas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->join('movimento_pastagem_destinos as d', 'd.id', '=', 'l.destino_id')
            ->where('m.fazenda_id', $fazendaId)->whereNull('m.desfeito_em')->whereIn('d.piquete_id', $piqueteIds)
            ->selectRaw('d.piquete_id as piquete_id, m.data as data, COUNT(*) as qtd')
            ->groupBy('d.piquete_id', 'm.data')->get()->groupBy('piquete_id');

        $saidas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->where('m.fazenda_id', $fazendaId)->whereNull('m.desfeito_em')->whereIn('l.piquete_origem_id', $piqueteIds)
            ->selectRaw('l.piquete_origem_id as piquete_id, m.data as data, COUNT(*) as qtd')
            ->groupBy('l.piquete_origem_id', 'm.data')->get()->groupBy('piquete_id');

        $animais = DB::table('animais')->where('fazenda_id', $fazendaId)->whereIn('piquete_id', $piqueteIds)
            ->selectRaw('piquete_id, status, data_saida, COUNT(*) as qtd')
            ->groupBy('piquete_id', 'status', 'data_saida')->get()->groupBy('piquete_id');

        $resultado = [];
        foreach ($piqueteIds as $id) {
            $agora = 0;
            $eventos = [];
            foreach ($entradas->get($id, collect()) as $e) {
                $eventos[] = [substr((string) $e->data, 0, 10), 0, (int) $e->qtd];
            }
            foreach ($saidas->get($id, collect()) as $s) {
                $eventos[] = [substr((string) $s->data, 0, 10), 1, -(int) $s->qtd];
            }
            $ultimaSaida = null;
            foreach ($animais->get($id, collect()) as $a) {
                if ($a->status === 'ativo') {
                    $agora += (int) $a->qtd;

                    continue;
                }
                if ($a->data_saida !== null) {
                    $dia = substr((string) $a->data_saida, 0, 10);
                    $eventos[] = [$dia, 1, -(int) $a->qtd];
                }
            }

            // No mesmo dia a entrada vale antes da saída: sair e entrar no dia não deixa o piquete vazio.
            usort($eventos, fn ($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
            $contagem = 0;
            $inicio = null;
            foreach ($eventos as [$dia, , $delta]) {
                $antes = $contagem;
                $contagem = max(0, $contagem + $delta);
                if ($antes === 0 && $contagem > 0) {
                    $inicio = $dia;
                }
                if ($antes > 0 && $contagem === 0) {
                    $ultimaSaida = $dia;
                }
            }

            $resultado[$id] = [
                'animais' => $agora,
                'vazio_desde' => $agora === 0 ? $ultimaSaida : null,
                'em_uso_desde' => $agora > 0 && $contagem > 0 ? $inicio : null,
                'ja_recebeu' => $entradas->has($id),
            ];
        }

        return $resultado;
    }
}
