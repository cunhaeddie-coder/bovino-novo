<?php

namespace App\Support\Rebanho;

use App\Models\Animal;
use App\Models\InformacaoDeIdade;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A idade do animal (DQ18, DN1). O nascido na fazenda tem o dia exato, pelo `DiaDoNascimento`. O resto tem o dia estimado pela
 * última informação não desfeita dele ou de um animal de origem, seguindo a cadeia das transferências. Sem nenhum dos dois, não
 * há idade. Só lê, em lote: nenhuma consulta por animal.
 */
final class IdadeDoAnimal
{
    public const MAXIMO_MESES = 240;

    /**
     * A idade de cada animal no dia `$hoje` (o dia da fazenda, "AAAA-MM-DD"), em meses completos.
     *
     * @param  list<int>  $ids
     * @return array<int, ?array{dia: string, meses: int, estimada: bool}> todo id pedido, nulo sem idade
     */
    public static function de(array $ids, string $hoje): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $idades = array_fill_keys($ids, null);

        $nascidos = [];
        foreach (array_chunk($ids, 1000) as $parte) {
            foreach (DB::table('animais')->whereIn('id', $parte)->where('tipo_origem', 'nascido_na_fazenda')->pluck('id') as $id) {
                $nascidos[] = (int) $id;
            }
        }

        foreach (DiaDoNascimento::dasCrias($nascidos) as $id => $dia) {
            $idades[$id] = ['dia' => $dia, 'meses' => self::meses($dia, $hoje), 'estimada' => false];
        }

        foreach (self::estimados(array_values(array_diff($ids, $nascidos))) as $id => $dia) {
            $idades[$id] = ['dia' => $dia, 'meses' => self::meses($dia, $hoje), 'estimada' => true];
        }

        return $idades;
    }

    /**
     * A idade para mostrar na lista e na ficha: a de hoje, e a do dia da saída para quem já saiu do rebanho (TP6, produtor 23/12/2026).
     *
     * @param  iterable<Animal>  $animais
     * @return array<int, ?array{dia: string, meses: int, estimada: bool}>
     */
    public static function dosAnimais(iterable $animais, string $hoje): array
    {
        $saidas = [];
        foreach ($animais as $animal) {
            $saidas[(int) $animal->id] = $animal->status === 'ativo' ? null : $animal->data_saida?->format('Y-m-d');
        }
        $idades = self::de(array_keys($saidas), $hoje);
        foreach ($saidas as $id => $saida) {
            if ($saida !== null && $idades[$id] !== null && $saida < $hoje) {
                $idades[$id]['meses'] = self::meses($idades[$id]['dia'], $saida);
            }
        }

        return $idades;
    }

    /** O dia do nascimento estimado de quem chegou em `$chegada` com `$meses` de idade. */
    public static function nascimentoEstimado(string $chegada, int $meses): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $chegada, 'UTC')->subMonthsNoOverflow($meses)->format('Y-m-d');
    }

    /**
     * A idade que veio do pedido: inteiro (ou texto só com dígitos) de 0 a 240; vazio é "não informada".
     *
     * @throws DomainException com `$recusa`
     */
    public static function mesesInformados(mixed $v, string $recusa): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v) && preg_match('/^[0-9]{1,3}$/', $v)) {
            $v = (int) $v;
        }
        if (! is_int($v) || $v < 0 || $v > self::MAXIMO_MESES) {
            throw new DomainException($recusa);
        }

        return $v;
    }

    /** Os meses completos entre o nascimento e o dia (zero quando o dia vem antes). */
    public static function meses(string $nascimento, string $hoje): int
    {
        [$ano, $mes, $dia] = array_map('intval', explode('-', $nascimento));
        [$anoHoje, $mesHoje, $diaHoje] = array_map('intval', explode('-', substr($hoje, 0, 10)));

        return max(0, ($anoHoje - $ano) * 12 + ($mesHoje - $mes) - ($diaHoje < $dia ? 1 : 0));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string> animal => AAAA-MM-DD (só os que têm informação não desfeita na cadeia)
     */
    private static function estimados(array $ids): array
    {
        // A cadeia de cada animal: ele e as origens (destino para origem), uma consulta por nível, como o `DiaDoNascimento`.
        $cadeia = [];
        $atuais = [];
        foreach ($ids as $id) {
            $cadeia[$id] = [$id => true];
            $atuais[$id] = $id;
        }
        for ($nivel = 0; $atuais !== [] && $nivel < 50; $nivel++) {
            $origemDe = [];
            foreach (array_chunk(array_values(array_unique($atuais)), 1000) as $parte) {
                foreach (DB::table('transferencia_animal')->whereIn('animal_destino_id', $parte)->orderBy('id')->get(['animal_destino_id', 'animal_origem_id']) as $l) {
                    $origemDe[(int) $l->animal_destino_id] = (int) $l->animal_origem_id;
                }
            }
            $proximos = [];
            foreach ($atuais as $id => $atual) {
                $origem = $origemDe[$atual] ?? null;
                if ($origem !== null && ! isset($cadeia[$id][$origem])) {
                    $cadeia[$id][$origem] = true;
                    $proximos[$id] = $origem;
                }
            }
            $atuais = $proximos;
        }

        $todos = [];
        foreach ($cadeia as $elos) {
            $todos += $elos;
        }

        $informado = []; // animal => [informação, dia]: a última de cada um
        foreach (array_chunk(array_keys($todos), 1000) as $parte) {
            $linhas = DB::table('informacao_idade_animais as a')
                ->join('informacoes_de_idade as i', 'i.id', '=', 'a.informacao_id')
                ->whereIn('a.animal_id', $parte)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('desfazeres')
                    ->whereColumn('desfazeres.registro_id', 'i.id')->where('desfazeres.tipo', InformacaoDeIdade::TIPO_DESFAZER))
                ->orderBy('i.id')
                ->get(['a.animal_id', 'a.informacao_id', 'a.nascimento_estimado']);
            foreach ($linhas as $linha) {
                $informado[(int) $linha->animal_id] = [(int) $linha->informacao_id, substr((string) $linha->nascimento_estimado, 0, 10)];
            }
        }

        $dias = [];
        foreach ($cadeia as $id => $elos) {
            $ultima = null;
            foreach (array_keys($elos) as $elo) {
                if (isset($informado[$elo]) && ($ultima === null || $informado[$elo][0] > $ultima[0])) {
                    $ultima = $informado[$elo];
                }
            }
            if ($ultima !== null) {
                $dias[$id] = $ultima[1];
            }
        }

        return $dias;
    }
}
