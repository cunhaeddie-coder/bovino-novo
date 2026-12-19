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
