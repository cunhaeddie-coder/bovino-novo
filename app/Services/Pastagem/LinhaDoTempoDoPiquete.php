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

            [$contagem, $inicio, $ultimaSaida] = self::percorrer($eventos);

            $resultado[$id] = [
                'animais' => $agora,
                'vazio_desde' => $agora === 0 ? $ultimaSaida : null,
                'em_uso_desde' => $agora > 0 && $contagem > 0 ? $inicio : null,
                'ja_recebeu' => $entradas->has($id),
            ];
        }

        return $resultado;
    }

    /**
     * A mesma linha do tempo conferida numa data (INV-040): só o que aconteceu até o dia, sem
     * olhar o lugar de hoje. `ocupantes` soma o que os movimentos e as saídas da fazenda dizem
     * com os animais que estão no piquete sem nenhuma entrada gravada (o lugar de antes).
     *
     * @param  int[]  $piqueteIds
     * @return array<int, array{ocupantes: int, vazio_desde: ?string, ja_recebeu: bool}>
     */
    public static function naData(int $fazendaId, array $piqueteIds, string $data): array
    {
        if ($piqueteIds === []) {
            return [];
        }

        $entradas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->join('movimento_pastagem_destinos as d', 'd.id', '=', 'l.destino_id')
            ->where('m.fazenda_id', $fazendaId)->whereNull('m.desfeito_em')->whereIn('d.piquete_id', $piqueteIds)->whereDate('m.data', '<=', $data)
            ->selectRaw('d.piquete_id as piquete_id, m.data as data, COUNT(*) as qtd')
            ->groupBy('d.piquete_id', 'm.data')->get()->groupBy('piquete_id');

        $saidas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->where('m.fazenda_id', $fazendaId)->whereNull('m.desfeito_em')->whereIn('l.piquete_origem_id', $piqueteIds)->whereDate('m.data', '<=', $data)
            ->selectRaw('l.piquete_origem_id as piquete_id, m.data as data, COUNT(*) as qtd')
            ->groupBy('l.piquete_origem_id', 'm.data')->get()->groupBy('piquete_id');

        $daFazenda = DB::table('animais')->where('fazenda_id', $fazendaId)->whereIn('piquete_id', $piqueteIds)
            ->where('status', '!=', 'ativo')->whereNotNull('data_saida')->whereDate('data_saida', '<=', $data)
            ->selectRaw('piquete_id, data_saida, COUNT(*) as qtd')
            ->groupBy('piquete_id', 'data_saida')->get()->groupBy('piquete_id');

        // Ativos no piquete sem nenhuma entrada gravada nele: o lugar de antes dos movimentos.
        $semEntrada = DB::table('animais as a')
            ->where('a.fazenda_id', $fazendaId)->where('a.status', 'ativo')->whereIn('a.piquete_id', $piqueteIds)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('movimento_pastagem_animais as l')
                    ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
                    ->join('movimento_pastagem_destinos as d', 'd.id', '=', 'l.destino_id')
                    ->whereColumn('l.animal_id', 'a.id')->whereColumn('d.piquete_id', 'a.piquete_id')->whereNull('m.desfeito_em');
            })
            ->selectRaw('a.piquete_id as piquete_id, COUNT(*) as qtd')->groupBy('a.piquete_id')->pluck('qtd', 'piquete_id');

        $resultado = [];
        foreach ($piqueteIds as $id) {
            $eventos = [];
            foreach ($entradas->get($id, collect()) as $e) {
                $eventos[] = [substr((string) $e->data, 0, 10), 0, (int) $e->qtd];
            }
            foreach ($saidas->get($id, collect()) as $s) {
                $eventos[] = [substr((string) $s->data, 0, 10), 1, -(int) $s->qtd];
            }
            foreach ($daFazenda->get($id, collect()) as $a) {
                $eventos[] = [substr((string) $a->data_saida, 0, 10), 1, -(int) $a->qtd];
            }
            [$contagem, , $ultimaSaida] = self::percorrer($eventos);

            $resultado[$id] = [
                'ocupantes' => $contagem + (int) ($semEntrada[$id] ?? 0),
                'vazio_desde' => $contagem === 0 ? $ultimaSaida : null,
                'ja_recebeu' => $entradas->has($id),
            ];
        }

        return $resultado;
    }

    /**
     * No mesmo dia a entrada vale antes da saída: sair e entrar no dia não deixa o piquete vazio.
     *
     * @param  array<int, array{0: string, 1: int, 2: int}>  $eventos  [dia, 0 entrada | 1 saída, variação]
     * @return array{0: int, 1: ?string, 2: ?string} a contagem no fim, o dia em que deixou de estar vazio e o dia em que ficou vazio
     */
    private static function percorrer(array $eventos): array
    {
        usort($eventos, fn ($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
        $contagem = 0;
        $inicio = null;
        $ultimaSaida = null;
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

        return [$contagem, $inicio, $ultimaSaida];
    }
}
