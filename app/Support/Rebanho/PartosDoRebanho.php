<?php

namespace App\Support\Rebanho;

use Illuminate\Support\Facades\DB;

/**
 * Os dias de parto de cada mãe (LC2.7, LC2.9, LC2.36, DPA3), lidos do dado e sem o nascimento desfeito: a linha de `nascimentos`
 * com a mãe só quando teve nascido morto (`mortos > 0`: o morto não tem animal) e, para o vivo, o animal nascido na fazenda pelo
 * `mae_id` de hoje dele e o dia da raiz da cadeia (o parto acompanha a correção da mãe). Parto no mesmo dia da mesma mãe conta
 * uma vez (gêmeos, linha e animal). Só lê.
 */
final class PartosDoRebanho
{
    /**
     * @param  list<int>|null  $maeIds  só estas mães; nulo = todas da fazenda
     * @return array<int, list<string>> mãe => dias (AAAA-MM-DD) em ordem crescente
     */
    public static function dias(int $fazendaId, ?array $maeIds = null): array
    {
        if ($maeIds === []) {
            return [];
        }
        $dias = [];

        $linhas = DB::table('nascimentos')->where('fazenda_id', $fazendaId)->whereNotNull('mae_id')->where('mortos', '>', 0)
            ->when($maeIds !== null, fn ($q) => $q->whereIn('mae_id', $maeIds))
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 'nascimentos.id')->where('desfazeres.tipo', 'nascimento'))
            ->get(['mae_id', 'data_nascimento']);
        foreach ($linhas as $l) {
            $dias[(int) $l->mae_id][substr((string) $l->data_nascimento, 0, 10)] = true;
        }

        $filhotes = DB::table('animais')->where('fazenda_id', $fazendaId)->whereNotNull('mae_id')->whereNotNull('data_entrada')
            ->where('tipo_origem', 'nascido_na_fazenda')->where('status', '!=', 'desfeito')
            ->when($maeIds !== null, fn ($q) => $q->whereIn('mae_id', $maeIds))
            ->get(['id', 'mae_id', 'data_entrada']);
        // PT1.01: a cria que veio por transferência tem `data_entrada` = o dia da transferência; o parto é o dia da raiz da cadeia.
        $diaDoNascimento = DiaDoNascimento::dasCrias($filhotes->pluck('id')->map(fn ($id) => (int) $id)->all());
        foreach ($filhotes as $f) {
            $dia = $diaDoNascimento[(int) $f->id] ?? null;
            if ($dia !== null) {
                $dias[(int) $f->mae_id][$dia] = true;
            }
        }

        return array_map(function (array $porDia) {
            $lista = array_keys($porDia);
            sort($lista);

            return $lista;
        }, $dias);
    }

    /**
     * Os dias de parto de cada animal contando também os das fazendas de onde ele veio por transferência não desfeita (o parto de
     * antes está no animal de origem). Só quem tem parto aparece.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>> animal (o pedido) => dias em ordem crescente
     */
    public static function diasComOrigens(array $ids): array
    {
        $donoDe = self::comOrigens($ids);
        if ($donoDe === []) {
            return [];
        }

        $partos = [];
        $porFazenda = DB::table('animais')->whereIn('id', array_keys($donoDe))->get(['id', 'fazenda_id'])->groupBy('fazenda_id');
        foreach ($porFazenda as $fazenda => $animais) {
            foreach (self::dias((int) $fazenda, $animais->pluck('id')->map(fn ($i) => (int) $i)->all()) as $mae => $dias) {
                foreach ($dias as $dia) {
                    $partos[$donoDe[$mae]][$dia] = true;
                }
            }
        }

        return array_map(function (array $porDia) {
            $lista = array_keys($porDia);
            sort($lista);

            return $lista;
        }, $partos);
    }

    /**
     * Cada animal pedido e os de onde ele veio por transferência não desfeita, uma consulta por nível.
     *
     * @param  list<int>  $ids
     * @return array<int, int> animal da cadeia => o animal pedido
     */
    public static function comOrigens(array $ids): array
    {
        $donoDe = [];
        foreach ($ids as $id) {
            $donoDe[(int) $id] = (int) $id;
        }
        $atuais = array_keys($donoDe);
        for ($nivel = 0; $atuais !== [] && $nivel < 50; $nivel++) {
            $proximos = [];
            foreach (array_chunk($atuais, 1000) as $parte) {
                $elos = DB::table('transferencia_animal as ta')->join('transferencias_fazenda as t', 't.id', '=', 'ta.transferencia_id')
                    ->whereIn('ta.animal_destino_id', $parte)
                    ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('desfazeres')->whereColumn('desfazeres.registro_id', 't.id')->where('desfazeres.tipo', 'transferencia'))
                    ->get(['ta.animal_destino_id', 'ta.animal_origem_id']);
                foreach ($elos as $elo) {
                    if (! isset($donoDe[(int) $elo->animal_origem_id])) {
                        $donoDe[(int) $elo->animal_origem_id] = $donoDe[(int) $elo->animal_destino_id];
                        $proximos[] = (int) $elo->animal_origem_id;
                    }
                }
            }
            $atuais = $proximos;
        }

        return $donoDe;
    }

    /**
     * O parto registrado de cada confirmação de prenhez (LC2.7): o primeiro parto da mesma mãe com dia igual ou depois do exame, e
     * cada parto marca uma confirmação só, a positiva mais recente até o dia dele.
     *
     * @param  iterable<object{id: int, vaca_id: int, resultado: string, data_confirmacao: mixed}>  $confirmacoes
     * @return array<int, string> id da confirmação => dia do parto
     */
    public static function registradoEm(int $fazendaId, iterable $confirmacoes): array
    {
        // DE21: o exame desfeito não é contado pelo parto.
        $confirmacoes = collect($confirmacoes);
        $desfeitos = DB::table('desfazeres')->where('tipo', 'confirmacao_prenhez')->whereIn('registro_id', $confirmacoes->pluck('id')->map(fn ($id) => (int) $id)->all())
            ->pluck('registro_id')->map(fn ($id) => (int) $id)->all();
        $porMae = [];
        foreach ($confirmacoes->reject(fn ($c) => in_array((int) $c->id, $desfeitos, true)) as $c) {
            if ($c->resultado === 'positivo') {
                $porMae[(int) $c->vaca_id][] = ['id' => (int) $c->id, 'dia' => substr((string) $c->data_confirmacao, 0, 10)];
            }
        }
        if ($porMae === []) {
            return [];
        }

        $partos = self::dias($fazendaId, array_keys($porMae));
        $marcadas = [];
        foreach ($porMae as $mae => $exames) {
            usort($exames, fn ($a, $b) => [$b['dia'], $b['id']] <=> [$a['dia'], $a['id']]);
            foreach ($partos[$mae] ?? [] as $parto) {
                foreach ($exames as $exame) {
                    if ($exame['dia'] <= $parto) {
                        $marcadas[$exame['id']] ??= $parto;
                        break;
                    }
                }
            }
        }

        return $marcadas;
    }
}
