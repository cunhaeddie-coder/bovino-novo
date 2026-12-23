<?php

namespace App\Services\Rebanho;

use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Services\Acesso;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\IdadeDoAnimal;
use App\Support\Rebanho\PartosDoRebanho;
use App\Support\Rebanho\ValorDeDesmama;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O que falta completar no rebanho (DA7, RB2, desenho 6): o sexo a sexar, a categoria que falta, o valor de desmama pendente
 * (LC2.12: o nascido na fazenda, já desmamado, com custo zero e sem estimativa) e as sugestões ("A novilha nº 12 pariu em
 * 05/12/2026. Passar para vaca?", LC2.15: a API só lista, o "Agora não" é do site). Só lê.
 */
class PendenciasDoRebanho
{
    /**
     * Acrescenta a condição do valor pendente a uma consulta de animais (usada no filtro `pendente=1` e no Painel).
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $consulta
     * @return T
     */
    public static function valorPendente($consulta)
    {
        return $consulta->where('tipo_origem', 'nascido_na_fazenda')->whereNotNull('categoria')->where('categoria', '!=', 'bezerro')
            ->where('custo_aquisicao', 0)->where('custo_e_estimativa', false);
    }

    /** A mesma conta do `valorPendente`, para uma linha lida do banco (o `Travas::animais`, o `getAttributes()` de um animal). */
    public static function linhaPendente(object $linha): bool
    {
        return $linha->tipo_origem === 'nascido_na_fazenda' && $linha->categoria !== null && $linha->categoria !== 'bezerro'
            && (float) $linha->custo_aquisicao == 0 && ! $linha->custo_e_estimativa;
    }

    /**
     * A recusa do custo pendente (CV1 = A, DCV1; VP3 = A, DCV12): cita o primeiro pendente na ordem de id, com a frase de quem
     * chama (a venda, o anúncio). As Configurações são lidas sem trava, só para escolher entre `$semValor` (o valor de desmama
     * do sexo não está lá) e `$comValor` (já está, e ninguém o aplicou ao animal). Cada frase leva um `%s`, o rótulo sem o nome.
     *
     * @param  Collection<int, object>  $linhas  as linhas do banco dos animais (as travadas, ou as lidas por quem não vende)
     */
    public static function recusarCustoPendente(int $fazendaId, Collection $linhas, string $semValor, string $comValor): void
    {
        $pendente = $linhas->sortBy('id')->first(fn (object $a) => self::linhaPendente($a));
        if ($pendente === null) {
            return;
        }

        $valor = ValorDeDesmama::da($fazendaId)->de($pendente->sexo, $pendente->raca ?? null);

        throw new DomainException(sprintf($valor === null ? $semValor : $comValor, RotuloDoAnimal::de($pendente->sexo, $pendente->categoria, (int) $pendente->id, true)));
    }

    /** @return array{a_sexar: int, sem_categoria: int, valor_de_desmama: list<int>, sugestoes: list<array{animal_id: int, frase: string}>, sugestoes_de_idade: list<array{tipo: string, animal_ids: list<int>, frase: string}>} */
    public function de(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        return $this->ler($fazendaId);
    }

    /** Sem a conferência de acesso: quem chama já a fez. @return array{a_sexar: int, sem_categoria: int, valor_de_desmama: list<int>, sugestoes: list<array{animal_id: int, frase: string}>, sugestoes_de_idade: list<array{tipo: string, animal_ids: list<int>, frase: string}>} */
    public function ler(int $fazendaId): array
    {
        $resumo = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->selectRaw('COALESCE(SUM(CASE WHEN sexo = ? THEN 1 ELSE 0 END), 0) as a_sexar', [Animal::SEXO_A_SEXAR])
            ->selectRaw('COALESCE(SUM(CASE WHEN categoria IS NULL THEN 1 ELSE 0 END), 0) as sem_categoria')
            ->first();

        $pendentes = self::valorPendente(DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo'))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [
            'a_sexar' => (int) $resumo->a_sexar,
            'sem_categoria' => (int) $resumo->sem_categoria,
            'valor_de_desmama' => $pendentes,
            'sugestoes' => $this->sugestoes($fazendaId),
            'sugestoes_de_idade' => $this->sugestoesDeIdade($fazendaId),
        ];
    }

    /** A novilha (fêmea `jovem`, ativa) com parto não desfeito, vivo ou morto. @return list<array{animal_id: int, frase: string}> */
    private function sugestoes(int $fazendaId): array
    {
        $novilhas = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')->where('sexo', Animal::SEXO_FEMEA)
            ->where('categoria', 'jovem')->orderBy('id')->get(['id', 'sexo', 'categoria']);
        if ($novilhas->isEmpty()) {
            return [];
        }

        $partos = PartosDoRebanho::dias($fazendaId, $novilhas->pluck('id')->map(fn ($id) => (int) $id)->all());
        $sugestoes = [];
        foreach ($novilhas as $n) {
            $dias = $partos[(int) $n->id] ?? [];
            if ($dias === []) {
                continue;
            }
            $dia = Carbon::createFromFormat('!Y-m-d', end($dias))->format('d/m/Y');
            $sugestoes[] = [
                'animal_id' => (int) $n->id,
                'frase' => RotuloDoAnimal::de($n->sexo, $n->categoria, (int) $n->id, true)." pariu em {$dia}. Passar para vaca?",
            ];
        }

        return $sugestoes;
    }

    /**
     * As sugestões pela idade (CI1 a CI3, FCI1). Só lê: nada muda sozinho, e o "Agora não" é do site.
     *  - `boi`: o garrote (macho `jovem`) que fez os meses de "garrote vira boi" (um cartão para todos);
     *  - `touro`: o mesmo, com a marca de futuro touro (um cartão por animal: a frase aprovada é de um);
     *  - `desmamar`: o `bezerro` que passou do fim da faixa da desmama.
     * O animal sem idade fica de fora; a estimada vale como a exata. A sugestão some para quem teve a categoria mudada à mão, ou a
     * mudança desfeita, já com a idade (na fazenda de agora ou nas de onde veio); a desmama desfeita conta para a de desmamar.
     *
     * @return list<array{tipo: string, animal_ids: list<int>, frase: string}>
     */
    private function sugestoesDeIdade(int $fazendaId): array
    {
        $animais = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')
            ->where(fn ($q) => $q->where('categoria', 'bezerro')
                ->orWhere(fn ($g) => $g->where('categoria', 'jovem')->where('sexo', Animal::SEXO_MACHO)))
            ->orderBy('id')->get(['id', 'sexo', 'categoria', 'funcao_reprodutiva']);
        if ($animais->isEmpty()) {
            return [];
        }

        $configuracao = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->first() ?? new ConfiguracaoFazenda;
        $boi = (int) $configuracao->boi_aos_meses;
        $ate = (int) $configuracao->desmama_ate_meses;
        $hoje = HojeDaFazenda::de($fazendaId);
        $idades = IdadeDoAnimal::de($animais->pluck('id')->map(fn ($id) => (int) $id)->all(), $hoje->data());

        // Quem já fez a idade, com os meses que a sugestão pede.
        $minimos = [];
        foreach ($animais as $a) {
            $minimo = $a->categoria === 'bezerro' ? $ate + 1 : $boi;
            if (($idades[(int) $a->id]['meses'] ?? -1) >= $minimo) {
                $minimos[(int) $a->id] = $minimo;
            }
        }
        if ($minimos === []) {
            return [];
        }
        $decididos = $this->decididos($hoje, $animais->pluck('categoria', 'id')->all(), $minimos, $idades);

        $bois = [];
        $touros = [];
        $desmamar = [];
        foreach ($animais as $a) {
            if (! isset($minimos[(int) $a->id]) || isset($decididos[(int) $a->id])) {
                continue;
            }
            if ($a->categoria === 'bezerro') {
                $desmamar[] = $a;
            } elseif ($a->funcao_reprodutiva === Animal::FUNCAO_TOURO) {
                $touros[] = $a;
            } else {
                $bois[] = $a;
            }
        }

        $meses = fn (int $n) => $n === 1 ? '1 mês' : "{$n} meses";
        $rotulo = fn (object $a) => RotuloDoAnimal::de($a->sexo, $a->categoria, (int) $a->id, true);
        $ids = fn (array $lista) => array_map(fn (object $a) => (int) $a->id, $lista);
        $sugestoes = [];
        if ($bois !== []) {
            $sugestoes[] = ['tipo' => 'boi', 'animal_ids' => $ids($bois), 'frase' => count($bois) === 1
                ? "{$rotulo($bois[0])} fez {$meses($boi)}. Passar para boi?"
                : count($bois)." garrotes fizeram {$meses($boi)}. Passar para boi?"];
        }
        foreach ($touros as $t) {
            $sugestoes[] = ['tipo' => 'touro', 'animal_ids' => [(int) $t->id], 'frase' => "{$rotulo($t)} (futuro touro) fez {$meses($boi)}. Passar para touro?"];
        }
        if ($desmamar !== []) {
            $sugestoes[] = ['tipo' => 'desmamar', 'animal_ids' => $ids($desmamar), 'frase' => count($desmamar) === 1
                ? "{$rotulo($desmamar[0])} já passou de {$meses($ate)}. Desmamar?"
                : count($desmamar)." bezerros já passaram de {$meses($ate)}. Desmamar?"];
        }

        return $sugestoes;
    }

    /**
     * Quem teve a categoria mudada, ou a mudança desfeita, num dia em que já tinha a idade da sugestão.
     *
     * @param  array<int, string>  $categorias  animal => categoria de hoje
     * @param  array<int, int>  $minimos  animal => os meses da sugestão dele
     * @param  array<int, ?array{dia: string, meses: int, estimada: bool}>  $idades
     * @return array<int, true>
     */
    private function decididos(HojeDaFazenda $hoje, array $categorias, array $minimos, array $idades): array
    {
        $donoDe = PartosDoRebanho::comOrigens(array_keys($minimos));
        $fazendas = DB::table('animais')->whereIn('id', array_keys($donoDe))->distinct()->pluck('fazenda_id')->all();

        $decididos = [];
        $marcar = function (mixed $animalIds, string $dia, bool $soBezerro) use (&$decididos, $donoDe, $categorias, $minimos, $idades): void {
            foreach (json_decode((string) $animalIds, true) ?: [] as $id) {
                $dono = $donoDe[(int) $id] ?? null;
                if ($dono === null || ($soBezerro && $categorias[$dono] !== 'bezerro')) {
                    continue;
                }
                if (IdadeDoAnimal::meses($idades[$dono]['dia'], $dia) >= $minimos[$dono]) {
                    $decididos[$dono] = true;
                }
            }
        };

        foreach (['reclassificacoes_categoria' => ['reclassificacao_categoria', 'data', false], 'desmamas' => ['desmama', null, true]] as $tabela => [$tipo, $coluna, $soBezerro]) {
            $linhas = DB::table($tabela)->whereIn('fazenda_id', $fazendas)->get($coluna === null ? ['id', 'animal_ids'] : ['id', 'animal_ids', $coluna]);
            $desfeitas = DB::table('desfazeres')->where('tipo', $tipo)->whereIn('fazenda_id', $fazendas)->pluck('created_at', 'registro_id');
            foreach ($linhas as $l) {
                // A mudança à mão conta pelo dia dela (a desmama, só quando desfeita); o desfazer, pelo dia dele.
                if ($coluna !== null && $l->{$coluna} !== null) {
                    $marcar($l->animal_ids, substr((string) $l->{$coluna}, 0, 10), $soBezerro);
                }
                if (isset($desfeitas[$l->id])) {
                    $marcar($l->animal_ids, $hoje->diaDe($desfeitas[$l->id]), $soBezerro);
                }
            }
        }

        return $decididos;
    }
}
