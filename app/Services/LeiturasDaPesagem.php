<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\SessaoPesagem;
use App\Services\Campo\LigacaoDoEnvio;
use App\Support\Rebanho\Desfeitos;
use App\Support\Rebanho\GanhoPorDia;
use App\Support\Rebanho\UltimoPeso;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * As leituras da pesagem (E4-A4.04, LP9, LP10): a lista de sessões, a sessão aberta com o ganho por dia de cada animal e os animais
 * ativos com o último peso. Só lê. O ganho por dia nasce na leitura (`GanhoPorDia`), com o anterior sendo a última pesagem NÃO desfeita
 * do animal num dia anterior (a de sessão desfeita não conta, mas aparece marcada). Sem uma consulta por animal.
 *
 * A sessão de outra fazenda e a que não existe dão a mesma resposta.
 */
class LeiturasDaPesagem
{
    public const POR_PAGINA = 20;

    /** @return array{sessoes: list<array<string, mixed>>} */
    public function lista(int $usuarioId, int $fazendaId, ?int $pagina = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $sessoes = SessaoPesagem::where('fazenda_id', $fazendaId)->orderByDesc('data')->orderByDesc('id')
            ->when($pagina !== null, fn ($q) => $q->skip((max(1, (int) $pagina) - 1) * self::POR_PAGINA)->take(self::POR_PAGINA + 1))->get();
        // Sem `pagina`, a lista inteira, como sempre: é o que o site de antes pede.
        $paginacao = $pagina === null ? [] : ['pagina' => max(1, $pagina), 'ha_mais' => $sessoes->count() > self::POR_PAGINA];
        if ($pagina !== null) {
            $sessoes = $sessoes->take(self::POR_PAGINA);
        }
        if ($sessoes->isEmpty()) {
            return ['sessoes' => []] + $paginacao;
        }

        // O ganho pede todas as pesagens dos animais destas sessões, e só deles.
        $pesagens = $this->pesagensDosAnimais(DB::table('pesagens')->whereIn('sessao_pesagem_id', $sessoes->pluck('id'))->distinct()->pluck('animal_id')->all());
        $ganhos = self::ganhos($pesagens);
        $porSessao = $pesagens->filter(fn ($p) => $p->sessao_pesagem_id !== null)->groupBy('sessao_pesagem_id');

        return ['sessoes' => $this->itens($fazendaId, $sessoes, $porSessao, $ganhos)] + $paginacao;
    }

    /** @return array{sessao: array<string, mixed>, animais: list<array<string, mixed>>} */
    public function sessao(int $usuarioId, int $fazendaId, int $sessaoId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $sessao = SessaoPesagem::where('fazenda_id', $fazendaId)->where('id', $sessaoId)->first();
        if ($sessao === null) {
            throw new DomainException('Pesagem não encontrada.');
        }

        $daSessao = DB::table('pesagens')->where('sessao_pesagem_id', $sessao->id)->orderBy('animal_id')->get(['id', 'animal_id', 'peso', 'media']);
        $ids = $daSessao->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        $pesagens = $this->pesagensDosAnimais($ids);
        $ganhos = self::ganhos($pesagens);
        $animais = Animal::whereIn('id', $ids)->get(['id', 'identificacao', 'nome', 'sexo', 'categoria'])->keyBy('id');

        $linhas = $daSessao->map(function ($p) use ($ganhos, $animais) {
            $g = $ganhos[(int) $p->id];
            $animal = $animais->get((int) $p->animal_id);

            return [
                'animal_id' => (int) $p->animal_id,
                'identificacao' => $animal?->identificacao, 'nome' => $animal?->nome, 'sexo' => $animal?->sexo, 'categoria' => $animal?->categoria,
                'peso' => (float) $p->peso, 'media' => (bool) $p->media,
                // INV-021: o anterior pela média leva a marca, como o peso da própria linha.
                'anterior' => $g['anterior'] === null ? null : ['peso' => $g['anterior']['peso'], 'dia' => $g['anterior']['dia'], 'media' => $g['anterior']['media']],
                'ganho' => $g['ganho'], 'ganho_media' => $g['ganho_media'],
            ];
        })->values()->all();

        $porSessao = $pesagens->filter(fn ($p) => (int) $p->sessao_pesagem_id === (int) $sessao->id)->groupBy('sessao_pesagem_id');

        return ['sessao' => $this->itens($fazendaId, collect([$sessao]), $porSessao, $ganhos)[0], 'animais' => $linhas];
    }

    /** @return array{animais: list<array<string, mixed>>} os ativos da fazenda, com o último peso (serve também ao pacote 7) */
    public function animais(int $usuarioId, int $fazendaId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $animais = Animal::with('lote:id,nome')->where('fazenda_id', $fazendaId)->where('status', 'ativo')->orderBy('id')->get();
        $ultimos = UltimoPeso::de($animais->pluck('id')->all());

        return ['animais' => $animais->map(fn (Animal $a) => [
            'id' => $a->id, 'identificacao' => $a->identificacao, 'nome' => $a->nome, 'sexo' => $a->sexo, 'categoria' => $a->categoria, 'raca' => $a->raca,
            'lote' => $a->lote ? ['id' => $a->lote->id, 'nome' => $a->lote->nome] : null,
            'ultimo_peso' => $ultimos[$a->id] ?? null,
        ])->values()->all()];
    }

    /**
     * O anterior e o ganho de cada pesagem (LP9), com a regra do `GanhoPorDia`: o anterior é a última pesagem não desfeita do animal
     * num dia anterior (no mesmo dia, a de maior id).
     *
     * @param  Collection<int, object>  $pesagens  linhas `{id, animal_id, peso, dia, media, desfeita}`
     * @return array<int, array{anterior: ?array{peso: float, dia: string, media: bool}, ganho: ?float, ganho_media: bool}>
     */
    public static function ganhos(Collection $pesagens): array
    {
        $resultado = [];
        foreach ($pesagens->groupBy('animal_id') as $doAnimal) {
            $anteriorDeOutroDia = null;
            $doDia = null;
            $diaAtual = null;
            foreach ($doAnimal->sortBy([['dia', 'asc'], ['id', 'asc']]) as $p) {
                if ($p->dia !== $diaAtual) {
                    $anteriorDeOutroDia = $doDia ?? $anteriorDeOutroDia;
                    $doDia = null;
                    $diaAtual = $p->dia;
                }
                $atual = ['peso' => (float) $p->peso, 'dia' => $p->dia, 'media' => (bool) $p->media];
                $resultado[(int) $p->id] = ['anterior' => $anteriorDeOutroDia] + GanhoPorDia::calcular($atual, $anteriorDeOutroDia);
                if (! $p->desfeita) {
                    $doDia = $atual;
                }
            }
        }

        return $resultado;
    }

    /**
     * Todas as pesagens dos animais (as desfeitas marcadas), numa consulta só.
     *
     * @param  array<int, int>  $animalIds
     * @return Collection<int, object>
     */
    public function pesagensDosAnimais(array $animalIds): Collection
    {
        $linhas = collect();
        foreach (array_chunk(array_values(array_unique(array_map('intval', $animalIds))), 5000) as $parte) {
            $linhas = $linhas->concat(DB::table('pesagens as p')->whereIn('p.animal_id', $parte)
                ->selectRaw("p.id, p.fazenda_id, p.animal_id, p.peso, p.media, p.sessao_pesagem_id, p.data_pesagem,
                    exists (select 1 from desfazeres d where d.tipo = 'sessao_pesagem' and d.registro_id = p.sessao_pesagem_id) as desfeita")
                ->get());
        }

        return $linhas->each(function ($p) {
            $p->dia = substr((string) $p->data_pesagem, 0, 10);
            $p->desfeita = (bool) $p->desfeita;
        });
    }

    /**
     * @param  Collection<int, SessaoPesagem>  $sessoes
     * @param  Collection<int|string, Collection<int, object>>  $porSessao
     * @param  array<int, array{anterior: ?array, ganho: ?float, ganho_media: bool}>  $ganhos
     * @return list<array<string, mixed>>
     */
    private function itens(int $fazendaId, Collection $sessoes, Collection $porSessao, array $ganhos): array
    {
        $lotes = DB::table('lotes')->whereIn('id', $sessoes->pluck('lote_id')->filter()->all())->pluck('nome', 'id');
        $compras = DB::table('compras')->leftJoin('fornecedores', 'fornecedores.id', '=', 'compras.fornecedor_id')
            ->whereIn('compras.id', $sessoes->pluck('compra_id')->filter()->all())->pluck('fornecedores.nome', 'compras.id');
        $usuarios = DB::table('usuarios')->whereIn('id', $sessoes->pluck('usuario_id')->merge($sessoes->pluck('validado_por'))->filter()->unique()->all())->pluck('nome', 'id');
        $doCampo = LigacaoDoEnvio::dos($fazendaId, 'sessao_pesagem', $sessoes->pluck('id'));
        $desfeitas = Desfeitos::de($fazendaId, 'sessao_pesagem', $sessoes->pluck('id')->all());

        return $sessoes->map(function (SessaoPesagem $s) use ($porSessao, $ganhos, $lotes, $compras, $usuarios, $desfeitas, $doCampo) {
            $linhas = $porSessao->get($s->id, collect());
            $pesos = $linhas->map(fn ($p) => (float) $p->peso);
            $comGanho = $linhas->filter(fn ($p) => ($ganhos[(int) $p->id]['ganho'] ?? null) !== null);
            $ganhosDaSessao = $comGanho->map(fn ($p) => $ganhos[(int) $p->id]['ganho']);

            return [
                'id' => $s->id,
                'data' => $s->data->format('Y-m-d'),
                'modo' => $s->modo,
                'lote' => $s->lote_id === null ? null : ['id' => (int) $s->lote_id, 'nome' => $lotes[$s->lote_id] ?? null],
                'compra' => $s->compra_id === null ? null : ['id' => (int) $s->compra_id, 'fornecedor' => $compras[$s->compra_id] ?? null],
                'animais' => $linhas->count(),
                'media_dos_pesos' => $pesos->isEmpty() ? null : round($pesos->avg(), 2),
                'media_dos_ganhos' => $ganhosDaSessao->isEmpty() ? null : round($ganhosDaSessao->avg(), 2),
                // INV-021: a média dos ganhos leva a marca quando algum ganho dela saiu de um peso pela média (desta sessão ou do anterior).
                'media_dos_ganhos_media' => $comGanho->contains(fn ($p) => $ganhos[(int) $p->id]['ganho_media']),
                'registrado_por' => $usuarios[$s->usuario_id] ?? null,
                // Pacote 7 (FVL1): a pesagem que veio do campo e passou pela validação (`validado_por`); `do_campo` traz o envio e a linha do desfazer.
                'validada_por' => $s->validado_por === null ? null : ($usuarios[$s->validado_por] ?? null),
                'do_campo' => $doCampo[(int) $s->id] ?? null,
                'desfeita' => $desfeitas[$s->id] ?? null,
            ];
        })->values()->all();
    }
}
