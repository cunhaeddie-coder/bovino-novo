<?php

namespace App\Services\Rebanho;

use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Services\Acesso;
use App\Support\Rebanho\PartosDoRebanho;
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

        $valor = ConfiguracaoFazenda::where('fazenda_id', $fazendaId)->first()?->valorDeDesmama($pendente->sexo);

        throw new DomainException(sprintf($valor === null ? $semValor : $comValor, RotuloDoAnimal::de($pendente->sexo, $pendente->categoria, (int) $pendente->id, true)));
    }

    /** @return array{a_sexar: int, sem_categoria: int, valor_de_desmama: list<int>, sugestoes: list<array{animal_id: int, frase: string}>} */
    public function de(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        return $this->ler($fazendaId);
    }

    /** Sem a conferência de acesso: quem chama já a fez. @return array{a_sexar: int, sem_categoria: int, valor_de_desmama: list<int>, sugestoes: list<array{animal_id: int, frase: string}>} */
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
}
