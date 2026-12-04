<?php

namespace App\Services\Pastagem;

use App\Support\PiqueteNaFrase;
use App\Support\RotuloDoAnimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O movimento lido (DAp6, contrato fechado em 04/12/2026): o mesmo objeto nas
 * linhas de entrada e saída do histórico do piquete, na resposta da gravação e
 * do desfazer e na lista da DAp7. Só leitura; nada é guardado.
 */
class MovimentoLido
{
    /**
     * @param  int[]  $movimentoIds
     * @return array<int, array<string, mixed>> o movimento lido, por id
     */
    public static function de(int $fazendaId, array $movimentoIds): array
    {
        $movimentoIds = array_values(array_unique($movimentoIds));
        if ($movimentoIds === []) {
            return [];
        }

        $movimentos = DB::table('movimentos_pastagem')->where('fazenda_id', $fazendaId)->whereIn('id', $movimentoIds)->get()->keyBy('id');
        $destinos = DB::table('movimento_pastagem_destinos')->whereIn('movimento_id', $movimentoIds)->orderBy('id')->get()->groupBy('movimento_id');
        $linhas = DB::table('movimento_pastagem_animais as l')
            ->join('animais as a', 'a.id', '=', 'l.animal_id')
            ->whereIn('l.movimento_id', $movimentoIds)
            ->orderBy('l.id')
            ->get(['l.movimento_id', 'l.destino_id', 'l.animal_id', 'l.piquete_origem_id', 'a.sexo', 'a.categoria', 'a.status'])
            ->groupBy('movimento_id');

        $piquetes = DB::table('piquetes')
            ->whereIn('id', collect([$destinos->flatten(1)->pluck('piquete_id'), $linhas->flatten(1)->pluck('piquete_origem_id')])->flatten()->filter()->unique()->all())
            ->get(['id', 'nome', 'arquivado_em']);
        $nomesDePiquete = $piquetes->pluck('nome', 'id');
        $arquivados = $piquetes->whereNotNull('arquivado_em')->pluck('nome', 'id')->all();
        $lotes = DB::table('lotes')->whereIn('id', $movimentos->pluck('lote_id')->filter()->unique()->all())->pluck('nome', 'id');
        $usuarios = DB::table('usuarios')
            ->whereIn('id', $movimentos->pluck('usuario_id')->merge($movimentos->pluck('desfeito_por'))->filter()->unique()->all())
            ->pluck('nome', 'id');
        $reabertos = self::reabertos($fazendaId, $movimentoIds, $nomesDePiquete);
        $depois = self::movimentosPosteriores($movimentos, $linhas);

        $lidos = [];
        foreach ($movimentos as $id => $m) {
            $doMovimento = $linhas->get($id, collect());
            $desfeito = $m->desfeito_em !== null;

            [$pode, $motivo] = $desfeito ? [false, null] : self::regraDoDesfazer($doMovimento, $depois[$id] ?? [], $arquivados);

            $lidos[(int) $id] = [
                'id' => (int) $id,
                'data' => substr((string) $m->data, 0, 10),
                'lote' => $m->lote_id === null ? null : ['id' => (int) $m->lote_id, 'nome' => $lotes[$m->lote_id] ?? null],
                'usuario' => $m->usuario_id === null ? null : ($usuarios[$m->usuario_id] ?? null),
                'carga' => $m->carga,
                'quantidade' => $doMovimento->count(),
                'destinos' => $destinos->get($id, collect())->map(fn ($d) => [
                    'piquete_id' => (int) $d->piquete_id,
                    'nome' => $nomesDePiquete[$d->piquete_id] ?? null,
                    'quantidade' => $doMovimento->where('destino_id', $d->id)->count(),
                    'descanso' => $d->descanso,
                    'dias_vazio' => $d->dias_vazio === null ? null : (int) $d->dias_vazio,
                    'prazo_descanso' => $d->prazo_descanso === null ? null : (int) $d->prazo_descanso,
                ])->values()->all(),
                'origens' => $doMovimento->groupBy(fn ($l) => $l->piquete_origem_id ?? 0)->map(fn ($grupo, $origem) => [
                    'piquete_id' => $origem === 0 ? null : (int) $origem,
                    'nome' => $origem === 0 ? null : ($nomesDePiquete[$origem] ?? null),
                    'quantidade' => $grupo->count(),
                ])->values()->all(),
                'grupos' => self::grupos($doMovimento),
                'reabertos' => $reabertos[$id] ?? [],
                'desfeito' => $desfeito ? [
                    'em' => self::iso($m->desfeito_em),
                    'usuario' => $m->desfeito_por === null ? null : ($usuarios[$m->desfeito_por] ?? null),
                ] : null,
                'pode_desfazer' => $pode,
                'motivo_nao_desfaz' => $motivo,
            ];
        }

        return $lidos;
    }

    /** @param  iterable<object>  $animais com `sexo` e `categoria` */
    public static function grupos(iterable $animais): array
    {
        $grupos = [];
        foreach ($animais as $a) {
            $chave = $a->sexo.'|'.$a->categoria;
            $grupos[$chave] ??= ['sexo' => $a->sexo, 'categoria' => $a->categoria, 'quantidade' => 0];
            $grupos[$chave]['quantidade']++;
        }
        // Sempre na mesma ordem: macho, fêmea, a sexar; dentro do sexo, bezerro, jovem, adulto, reprodutor.
        $sexos = ['macho' => 0, 'femea' => 1, 'a_sexar' => 2];
        $categorias = ['bezerro' => 0, 'jovem' => 1, 'adulto' => 2, 'reprodutor' => 3];
        uasort($grupos, fn ($a, $b) => [$sexos[$a['sexo']] ?? 9, $categorias[$a['categoria']] ?? 9, (string) $a['categoria']]
            <=> [$sexos[$b['sexo']] ?? 9, $categorias[$b['categoria']] ?? 9, (string) $b['categoria']]);

        return array_values($grupos);
    }

    public static function iso(mixed $momento): ?string
    {
        return $momento === null ? null : Carbon::parse($momento, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A regra do desfazer, lida sem trava (DAp7): todos os animais ativos e
     * nenhum movido de novo depois e nenhum voltando a um piquete arquivado (DAp13).
     * Fala do animal de menor id e, nas origens arquivadas, do piquete de menor id.
     *
     * @param  iterable<object>  $linhas
     * @param  array<int, int>  $movidosDeNovo  ids dos animais com movimento não desfeito depois deste
     * @param  array<int, string>  $arquivados  nome por id dos piquetes arquivados (basta trazer os das origens)
     * @return array{0: bool, 1: ?string}
     */
    public static function regraDoDesfazer(iterable $linhas, array $movidosDeNovo, array $arquivados = []): array
    {
        $saiu = collect($linhas)->where('status', '!=', 'ativo')->sortBy('animal_id')->first();
        if ($saiu) {
            return [false, 'Este movimento não se desfaz: '.RotuloDoAnimal::de($saiu->sexo, $saiu->categoria, (int) $saiu->animal_id).' já saiu da fazenda.'];
        }
        $movido = collect($linhas)->whereIn('animal_id', $movidosDeNovo)->sortBy('animal_id')->first();
        if ($movido) {
            return [false, 'Este movimento não se desfaz: '.RotuloDoAnimal::de($movido->sexo, $movido->categoria, (int) $movido->animal_id).' já foi movido de novo.'];
        }

        $origemArquivada = collect($linhas)->pluck('piquete_origem_id')->filter()->map(fn ($id) => (int) $id)
            ->unique()->sort()->first(fn ($id) => array_key_exists($id, $arquivados));
        if ($origemArquivada !== null) {
            $piquete = PiqueteNaFrase::de($arquivados[$origemArquivada]);

            return [false, "Este movimento não se desfaz: o {$piquete} está arquivado. Reative o {$piquete} para desfazer."];
        }

        return [true, null];
    }

    /**
     * Para cada movimento, os animais dele que têm outro movimento não desfeito com id maior.
     *
     * @return array<int, array<int, int>>
     */
    private static function movimentosPosteriores($movimentos, $linhas): array
    {
        $animais = $linhas->flatten(1)->pluck('animal_id')->unique()->all();
        if ($animais === []) {
            return [];
        }
        $outros = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->whereIn('l.animal_id', $animais)->whereNull('m.desfeito_em')
            ->get(['l.movimento_id', 'l.animal_id'])->groupBy('animal_id');

        $resultado = [];
        foreach ($movimentos as $id => $m) {
            foreach ($linhas->get($id, collect()) as $linha) {
                if ($outros->get($linha->animal_id, collect())->contains(fn ($o) => (int) $o->movimento_id > (int) $id)) {
                    $resultado[$id][] = (int) $linha->animal_id;
                }
            }
        }

        return $resultado;
    }

    /**
     * Os piquetes cuja situação à mão o movimento abriu (as linhas `reaberto` do histórico).
     *
     * @return array<int, array<int, array{piquete_id: int, nome: ?string}>>
     */
    private static function reabertos(int $fazendaId, array $movimentoIds, $nomesDePiquete): array
    {
        $linhas = DB::table('piquete_historico')->where('fazenda_id', $fazendaId)->where('tipo', 'reaberto')->orderBy('id')->get();
        $resultado = [];
        foreach ($linhas as $linha) {
            $movimento = (int) (json_decode((string) $linha->alteracoes, true)['movimento_id'] ?? 0);
            if ($movimento === 0 || ! in_array($movimento, $movimentoIds, true) || $linha->piquete_id === null) {
                continue;
            }
            $nome = $nomesDePiquete[$linha->piquete_id] ?? DB::table('piquetes')->where('id', $linha->piquete_id)->value('nome');
            $resultado[$movimento][] = ['piquete_id' => (int) $linha->piquete_id, 'nome' => $nome];
        }

        return $resultado;
    }
}
