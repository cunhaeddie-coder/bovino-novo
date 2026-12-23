<?php

namespace App\Services\Pastagem;

use App\Models\Piquete;
use Illuminate\Support\Facades\DB;

/**
 * A ocupação e a lotação do piquete (DAp6, INV-070). Adulto e reprodutor contam
 * 1; bezerro e jovem, a proporção da fazenda (cabeças ÷ animais, a forma C da
 * DQ18); o animal sem categoria da lista fica à parte, fora da conta. Só leitura.
 */
class LotacaoDoPiquete
{
    public const CATEGORIAS = ['adulto', 'reprodutor', 'bezerro', 'jovem', 'sem_categoria'];

    /**
     * @param  array<int, Piquete>  $piquetes
     * @param  array<string, mixed>  $configuracao  as colunas de `configuracoes_fazenda` (vazio sem linha)
     * @return array<int, array<string, mixed>> a `ocupacao` de cada piquete, por id
     */
    public static function de(int $fazendaId, array $piquetes, array $configuracao, int $mesDeHoje): array
    {
        $ids = array_map(fn (Piquete $p) => $p->id, $piquetes);
        if ($ids === []) {
            return [];
        }

        $animais = DB::table('animais as a')
            ->leftJoin('lotes as l', 'l.id', '=', 'a.lote_id')
            ->where('a.fazenda_id', $fazendaId)->where('a.status', 'ativo')->whereIn('a.piquete_id', $ids)
            ->selectRaw('a.piquete_id as piquete_id, a.lote_id as lote_id, l.nome as lote_nome, a.categoria as categoria, COUNT(*) as qtd')
            ->groupBy('a.piquete_id', 'a.lote_id', 'l.nome', 'a.categoria')
            ->get()->groupBy('piquete_id');

        $loteIds = $animais->flatten(1)->pluck('lote_id')->filter()->unique()->all();
        $totais = $loteIds === [] ? collect() : DB::table('animais')
            ->where('fazenda_id', $fazendaId)->where('status', 'ativo')->whereIn('lote_id', $loteIds)
            ->selectRaw('lote_id, COUNT(*) as qtd')->groupBy('lote_id')->pluck('qtd', 'lote_id');

        $resultado = [];
        foreach ($piquetes as $piquete) {
            $porCategoria = array_fill_keys(self::CATEGORIAS, 0);
            $soltosPorCategoria = array_fill_keys(self::CATEGORIAS, 0);
            $lotes = [];
            $soltos = 0;

            foreach ($animais->get($piquete->id, collect()) as $linha) {
                $categoria = in_array($linha->categoria, ['adulto', 'reprodutor', 'bezerro', 'jovem'], true) ? $linha->categoria : 'sem_categoria';
                $porCategoria[$categoria] += (int) $linha->qtd;
                if ($linha->lote_id === null) {
                    $soltos += (int) $linha->qtd;
                    $soltosPorCategoria[$categoria] += (int) $linha->qtd;

                    continue;
                }
                $lotes[$linha->lote_id] ??= ['lote_id' => (int) $linha->lote_id, 'nome' => $linha->lote_nome, 'quantidade' => 0, 'total_do_lote' => (int) ($totais[$linha->lote_id] ?? 0)];
                $lotes[$linha->lote_id]['quantidade'] += (int) $linha->qtd;
            }
            usort($lotes, fn ($a, $b) => [$b['quantidade'], $a['lote_id']] <=> [$a['quantidade'], $b['lote_id']]);

            $cabecas = self::cabecasAdultas($porCategoria, $configuracao);
            $semConta = $cabecas === null;
            $capacidade = self::capacidadeDeHoje($piquete, $configuracao, $mesDeHoje);

            $faltam = [];
            if ($semConta) {
                $faltam[] = 'categorias';
            }
            if ($capacidade === null) {
                $faltam[] = 'capacidade';
            }

            $resultado[$piquete->id] = [
                'por_categoria' => $porCategoria,
                'por_lote' => $lotes,
                'soltos' => $soltos,
                'soltos_por_categoria' => $soltosPorCategoria,
                'cabecas_adultas' => $cabecas,
                'capacidade_hoje' => $capacidade,
                'acima' => $cabecas !== null && $capacidade !== null && $cabecas > $capacidade,
                'faltam' => $faltam,
            ];
        }

        return $resultado;
    }

    /**
     * As cabeças adultas de uma contagem por categoria; nulo com bezerro ou jovem sem a conta configurada.
     *
     * @param  array<string, int>  $porCategoria
     * @param  array<string, mixed>  $configuracao
     */
    public static function cabecasAdultas(array $porCategoria, array $configuracao): ?float
    {
        $contaBezerro = self::conta($configuracao, 'bezerro');
        $contaJovem = self::conta($configuracao, 'jovem');
        $bezerros = (int) ($porCategoria['bezerro'] ?? 0);
        $jovens = (int) ($porCategoria['jovem'] ?? 0);
        if (($bezerros > 0 && $contaBezerro === null) || ($jovens > 0 && $contaJovem === null)) {
            return null;
        }

        return round(
            (int) ($porCategoria['adulto'] ?? 0) + (int) ($porCategoria['reprodutor'] ?? 0)
            + $bezerros * ($contaBezerro ?? 0) + $jovens * ($contaJovem ?? 0),
            2
        );
    }

    /** A fração "cabeças ÷ animais", nunca o decimal arredondado; sem a proporção, o decimal; sem nenhum, nulo. */
    private static function conta(array $configuracao, string $categoria): ?float
    {
        $animais = (int) ($configuracao["conta_{$categoria}_animais"] ?? 0);
        $cabecas = $configuracao["conta_{$categoria}_cabecas"] ?? null;
        if ($animais > 0 && $cabecas !== null) {
            return (int) $cabecas / $animais;
        }

        return isset($configuracao["conta_{$categoria}"]) ? (float) $configuracao["conta_{$categoria}"] : null;
    }

    /** A média, ou a das águas ou a da seca pelo mês de hoje e os meses de seca da fazenda. */
    public static function capacidadeDeHoje(Piquete $piquete, array $configuracao, int $mesDeHoje): ?int
    {
        $valor = match ($configuracao['capacidade_estacao'] ?? null) {
            'media_ano' => $piquete->capacidade_media,
            'aguas_seca' => in_array($mesDeHoje, self::meses($configuracao['meses_seca'] ?? null), true)
                ? $piquete->capacidade_seca : $piquete->capacidade_aguas,
            default => null,
        };

        return $valor === null ? null : (int) $valor;
    }

    /** @return int[] */
    private static function meses(mixed $meses): array
    {
        if (is_string($meses)) {
            $meses = json_decode($meses, true);
        }

        return is_array($meses) ? array_map('intval', $meses) : [];
    }
}
