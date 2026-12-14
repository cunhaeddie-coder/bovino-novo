<?php

namespace App\Services\Pastagem;

use App\Models\Animal;
use App\Models\MovimentoPastagem;
use App\Models\MovimentoPastagemAnimal;
use App\Models\MovimentoPastagemDestino;
use App\Models\Piquete;
use App\Models\PiqueteHistorico;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\RotuloDoAnimal;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O movimento da pastagem (DAp7, contrato fechado em 04/12/2026): mover o lote
 * inteiro, uma parte, animais escolhidos ou o lote dividido; a prévia; o
 * desfazer; o histórico. Cada ação é uma transação que trava, pela ajuda `Travas`
 * e só pela chave (DAp15): lote, animais, movimento, piquetes, nessa ordem. Nenhuma
 * leitura comum antes da última trava: a foto do REPEATABLE READ nasce depois delas
 * e vê tudo o que fez commit durante a espera. Confere em PHP, nas linhas travadas,
 * e só então grava o movimento, os destinos, uma linha por animal, o lugar atual
 * de cada um e o evento. O descanso (INV-040) é conferido na data do movimento,
 * pela linha do tempo do piquete (DAp6).
 */
class MovimentoPastagemService
{
    use RegistraEventoDominio;

    private const CATEGORIAS = ['bezerro', 'jovem', 'adulto', 'reprodutor'];

    private const COLUNAS_DO_ANIMAL = ['id', 'sexo', 'categoria', 'piquete_id', 'status', 'data_entrada'];

    // ------------------------------------------------------------------ mover

    /**
     * @param  array<string, mixed>  $corpo  `data`, `chave_idempotencia`, `selecao`, `destinos` e `reabrir` (DAp7)
     * @return array{reenvio_detectado: bool, movimento: array<string, mixed>}
     */
    public function mover(int $usuarioId, int $fazendaId, array $corpo): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $chave = $this->chave($corpo['chave_idempotencia'] ?? null);

        if ($existente = $this->movimentoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, (int) $existente->id, true);
        }
        // DAr13: o horário da fazenda é lido antes da transação (a leitura comum fixaria a foto do REPEATABLE READ).
        $hoje = HojeDaFazenda::de($fazendaId);
        $this->dia($corpo['data'] ?? null, $hoje);

        try {
            $feito = DB::transaction(fn () => $this->moverNaTransacao($usuarioId, $fazendaId, $corpo, $chave, $hoje));
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->movimentoDaChave($fazendaId, $chave))) {
                return $this->resposta($fazendaId, (int) $existente->id, true);
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $feito['id'], $feito['reenvio']);
    }

    /**
     * O movimento sem transação própria: quem chama já abriu a dela (o "levar" do colocar no lote, PG12).
     * Trava os animais e depois os piquetes (DAp15), confere sob a trava e grava tudo. Com `$travadas`
     * (o colocar já travou os animais e os piquetes), não trava de novo.
     *
     * @param  array<string, mixed>  $corpo  como o de `mover`; `reabrir` é opcional
     * @param  HojeDaFazenda  $hoje  o horário da fazenda, criado antes da transação (DAr13)
     * @param  bool  $semMovimentoSeNinguemSeMove  em vez de recusar, devolve nulo quando ninguém precisa se mover
     * @param  ?int  $loteId  o lote do movimento numa seleção de animais (o "levar" é do lote)
     * @param  bool  $levarDoLote  o "levar" do colocar no lote (Q1, aceitar): o destino com situação à mão é aceito sem pedir a abertura e a situação não muda
     * @param  ?array{animais: Collection<int, object>, piquetes: Collection<int, Piquete>}  $travadas  as linhas que o chamador já travou (seleção por animais)
     * @return ?array{id: int, reenvio: bool}
     */
    public function moverNaTransacao(int $usuarioId, int $fazendaId, array $corpo, string $chave, HojeDaFazenda $hoje, bool $semMovimentoSeNinguemSeMove = false, ?int $loteId = null, bool $levarDoLote = false, ?array $travadas = null): ?array
    {
        $data = $this->dia($corpo['data'] ?? null, $hoje);

        if ($travadas === null) {
            // Todas as travas primeiro (DAp15): o lote e os animais da seleção, depois os piquetes (destinos e lugar atual).
            $travada = $this->travarSelecao($fazendaId, $corpo['selecao'] ?? null);
            $piquetes = app(Travas::class)->piquetes([
                ...$this->idsDosDestinos($corpo['destinos'] ?? null),
                ...$travada['animais']->pluck('piquete_id')->filter()->map(fn ($id) => (int) $id)->all(),
            ]);
        } else {
            $travada = $this->selecaoJaTravada($corpo['selecao'] ?? null, $travadas['animais']);
            $piquetes = $travadas['piquetes'];
        }
        // A primeira leitura comum, depois da última trava: o mesmo pedido pode ter acabado de gravar (a UNIQUE é a última barreira).
        if ($existente = $this->movimentoDaChave($fazendaId, $chave)) {
            return ['id' => (int) $existente->id, 'reenvio' => true];
        }
        $animais = $this->validarSelecao($travada);
        $destinos = $this->resolverDestinos($fazendaId, $corpo['destinos'] ?? null, $piquetes);

        $plano = $this->planejar($animais, $destinos, $data, $travada['tipo'] === 'lote', $semMovimentoSeNinguemSeMove);
        if ($plano === null) {
            return null;
        }

        $reabrir = array_map('intval', is_array($corpo['reabrir'] ?? null) ? $corpo['reabrir'] : []);
        foreach ($plano['destinos'] as $d) {
            $p = $d['piquete'];
            if (! $levarDoLote && $d['movem']->isNotEmpty() && $p->situacao_manual !== null && ! in_array((int) $p->id, $reabrir, true)) {
                throw new DomainException('Confirme a abertura do '.PiqueteNaFrase::de($p->nome).'.');
            }
        }

        $descansos = $this->descansos($fazendaId, $plano, $data);

        $movimento = MovimentoPastagem::create([
            'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId, 'data' => $data,
            'lote_id' => $travada['lote_id'] ?? $loteId, 'chave_idempotencia' => $chave,
        ]);

        $destinosGravados = [];
        $reabertos = [];
        foreach ($plano['destinos'] as $d) {
            if ($d['movem']->isEmpty()) {
                continue;
            }
            $p = $d['piquete'];
            [$descanso, $diasVazio, $prazo] = $descansos[(int) $p->id];
            $destino = MovimentoPastagemDestino::create([
                'movimento_id' => $movimento->id, 'piquete_id' => $p->id,
                'descanso' => $descanso, 'dias_vazio' => $diasVazio, 'prazo_descanso' => $prazo,
            ]);
            foreach ($d['movem'] as $animal) {
                MovimentoPastagemAnimal::create([
                    'movimento_id' => $movimento->id, 'destino_id' => $destino->id,
                    'animal_id' => $animal->id, 'piquete_origem_id' => $animal->piquete_id,
                ]);
            }
            Animal::whereIn('id', $d['movem']->pluck('id')->all())->update(['piquete_id' => $p->id]);
            $destinosGravados[] = ['piquete_id' => (int) $p->id, 'quantidade' => $d['movem']->count()];

            if (! $levarDoLote && $p->situacao_manual !== null) {
                $codigoAntes = $p->situacao_manual;
                $desde = substr((string) $p->situacao_manual_desde, 0, 10);
                $p->forceFill(['situacao_manual' => null, 'situacao_manual_desde' => null])->save();
                PiqueteHistorico::create([
                    'fazenda_id' => $fazendaId, 'piquete_id' => $p->id, 'usuario_id' => $usuarioId, 'tipo' => 'reaberto',
                    'alteracoes' => [
                        'situacao_manual' => [$codigoAntes, null],
                        'situacao_manual_desde' => [$desde, null],
                        'movimento_id' => (int) $movimento->id,
                    ],
                    'chave_idempotencia' => "{$chave}:reaberto:{$p->id}",
                ]);
                $reabertos[] = (int) $p->id;
            }
        }

        $this->registrarEvento('animais_movidos', $fazendaId, $chave, [
            'tipo' => 'animais_movidos', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
            'movimento_id' => (int) $movimento->id, 'data' => $data, 'lote_id' => $movimento->lote_id,
            'destinos' => $destinosGravados, 'reabertos' => $reabertos,
        ], $usuarioId);

        return ['id' => (int) $movimento->id, 'reenvio' => false];
    }

    // ------------------------------------------------------------------ prévia

    /**
     * As mesmas recusas da gravação, menos a da abertura, sem gravar nada.
     *
     * @param  array<string, mixed>  $corpo
     * @return array<string, mixed>
     */
    public function previa(int $usuarioId, int $fazendaId, array $corpo): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $hoje = HojeDaFazenda::de($fazendaId);
        $data = $this->dia($corpo['data'] ?? null, $hoje);

        $travada = $this->lerSelecao($fazendaId, $corpo['selecao'] ?? null);
        $animais = $this->validarSelecao($travada);
        $destinos = $this->resolverDestinos($fazendaId, $corpo['destinos'] ?? null, null);
        $plano = $this->planejar($animais, $destinos, $data, $travada['tipo'] === 'lote', false);

        $configuracao = (array) (DB::table('configuracoes_fazenda')->where('fazenda_id', $fazendaId)->first() ?? []);
        $mes = (int) $hoje->dia()->format('n');
        $descansos = $this->descansos($fazendaId, $plano, $data);

        $idsDosPiquetes = array_map(fn ($d) => (int) $d['piquete']->id, $plano['destinos']);
        $deAgora = DB::table('animais')->where('fazenda_id', $fazendaId)->where('status', 'ativo')->whereIn('piquete_id', $idsDosPiquetes)
            ->get(['id', 'categoria', 'piquete_id'])->groupBy('piquete_id');
        $movem = collect($plano['destinos'])->flatMap(fn ($d) => $d['movem']->pluck('id'))->flip();

        $lista = [];
        foreach ($plano['destinos'] as $d) {
            $p = $d['piquete'];
            // Quem está lá e não sai, mais quem entra.
            $contagem = array_fill_keys(LotacaoDoPiquete::CATEGORIAS, 0);
            foreach ($deAgora->get($p->id, collect()) as $a) {
                if (! $movem->has($a->id)) {
                    $contagem[$this->categoriaDaConta($a->categoria)]++;
                }
            }
            foreach ($d['movem'] as $a) {
                $contagem[$this->categoriaDaConta($a->categoria)]++;
            }
            $cabecas = LotacaoDoPiquete::cabecasAdultas($contagem, $configuracao);
            $capacidade = LotacaoDoPiquete::capacidadeDeHoje($p, $configuracao, $mes);
            [$descanso, $diasVazio, $prazo] = $d['movem']->isEmpty() ? [null, null, null] : $descansos[(int) $p->id];

            $lista[] = [
                'piquete_id' => (int) $p->id, 'nome' => $p->nome,
                'animal_ids' => $d['movem']->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'quantidade' => $d['movem']->count(),
                'descanso' => $descanso, 'dias_vazio' => $diasVazio, 'prazo_descanso' => $prazo,
                'cabecas_adultas_depois' => $cabecas,
                'capacidade_hoje' => $capacidade,
                'acima' => $cabecas !== null && $capacidade !== null && $cabecas > $capacidade,
                'situacao_manual' => $p->situacao_manual === null ? null : [
                    'codigo' => $p->situacao_manual, 'desde' => substr((string) $p->situacao_manual_desde, 0, 10),
                ],
            ];
        }

        $porCategoria = array_fill_keys(LotacaoDoPiquete::CATEGORIAS, 0);
        foreach ($animais as $a) {
            $porCategoria[$this->categoriaDaConta($a->categoria)]++;
        }

        return [
            'selecao' => ['quantidade' => $animais->count(), 'cabecas_adultas' => LotacaoDoPiquete::cabecasAdultas($porCategoria, $configuracao)],
            'destinos' => $lista,
            'ficam' => $plano['ficam']->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    // ------------------------------------------------------------------ desfazer

    /** @return array{reenvio_detectado: bool, movimento: array<string, mixed>} */
    public function desfazer(int $usuarioId, int $fazendaId, int $movimentoId, string $chave): array
    {
        $chave = $this->chave($chave);
        // A recusa da casa primeiro (como o mover); depois o movimento que não é da fazenda.
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        if (! MovimentoPastagem::where('fazenda_id', $fazendaId)->where('id', $movimentoId)->exists()) {
            throw new DomainException('Movimento não encontrado.');
        }

        if ($feito = $this->desfeitoDaChave($fazendaId, $chave)) {
            return $this->resposta($fazendaId, $feito, true);
        }

        try {
            // Fora da transação só se leem ids que não mudam: os animais e os piquetes (origens e destinos) do movimento.
            $linhasDeFora = DB::table('movimento_pastagem_animais')->where('movimento_id', $movimentoId)->orderBy('animal_id')->get(['animal_id', 'piquete_origem_id']);
            $idsDosAnimais = $linhasDeFora->pluck('animal_id')->map(fn ($id) => (int) $id)->all();
            $idsDosPiquetes = [
                ...$linhasDeFora->pluck('piquete_origem_id')->filter()->map(fn ($id) => (int) $id)->all(),
                ...DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimentoId)->pluck('piquete_id')->map(fn ($id) => (int) $id)->all(),
            ];

            $reenvio = DB::transaction(function () use ($usuarioId, $fazendaId, $movimentoId, $chave, $idsDosAnimais, $idsDosPiquetes) {
                // DAp15: animais, movimento, piquetes (origens e destinos numa consulta só); só então a primeira leitura comum.
                $travas = app(Travas::class);
                $travas->animais($idsDosAnimais);
                $movimento = $travas->movimento($movimentoId);
                if ($movimento === null || (int) $movimento->fazenda_id !== $fazendaId) {
                    throw new DomainException('Movimento não encontrado.');
                }
                $piquetes = $travas->piquetes($idsDosPiquetes);

                if ($this->desfeitoDaChave($fazendaId, $chave) !== null) {
                    return true;
                }
                if ($movimento->desfeito_em !== null) {
                    throw new DomainException('Este movimento já foi desfeito.');
                }

                $linhas = DB::table('movimento_pastagem_animais as l')
                    ->join('animais as a', 'a.id', '=', 'l.animal_id')
                    ->where('l.movimento_id', $movimentoId)->orderBy('l.animal_id')
                    ->get(['l.animal_id', 'l.piquete_origem_id', 'a.sexo', 'a.categoria', 'a.status']);
                $movidosDeNovo = DB::table('movimento_pastagem_animais as l')
                    ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
                    ->whereIn('l.animal_id', $idsDosAnimais)->whereNull('m.desfeito_em')->where('m.id', '>', $movimentoId)
                    ->pluck('l.animal_id')->map(fn ($id) => (int) $id)->all();
                // DAp13: o arquivado_em das origens, conferido nos piquetes já travados.
                $idsDasOrigens = $linhas->pluck('piquete_origem_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                $arquivados = $piquetes->whereIn('id', $idsDasOrigens)->whereNotNull('arquivado_em')->pluck('nome', 'id')->all();
                [$pode, $motivo] = MovimentoLido::regraDoDesfazer($linhas, $movidosDeNovo, $arquivados);
                if (! $pode) {
                    throw new DomainException($motivo);
                }

                foreach ($linhas->groupBy(fn ($l) => $l->piquete_origem_id ?? 0) as $origem => $grupo) {
                    Animal::whereIn('id', $grupo->pluck('animal_id')->all())->update(['piquete_id' => $origem === 0 ? null : $origem]);
                }
                $movimento->forceFill(['desfeito_em' => now(), 'desfeito_por' => $usuarioId])->save();

                $devolvidas = $this->devolverSituacoes($fazendaId, $usuarioId, $movimentoId, $chave, $piquetes);

                $this->registrarEvento('movimento_pastagem_desfeito', $fazendaId, $chave, [
                    'tipo' => 'movimento_pastagem_desfeito', 'fazenda_id' => $fazendaId, 'usuario_id' => $usuarioId,
                    'movimento_id' => $movimentoId, 'quantidade' => $linhas->count(), 'situacoes_devolvidas' => $devolvidas,
                ], $usuarioId);

                return false;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($feito = $this->desfeitoDaChave($fazendaId, $chave)) {
                    return $this->resposta($fazendaId, $feito, true);
                }
                throw new DomainException('Esta chave já foi usada em outra ação.');
            }
            throw $e;
        }

        return $this->resposta($fazendaId, $movimentoId, $reenvio);
    }

    // ------------------------------------------------------------------ histórico

    /** @return array{movimentos: array<int, array<string, mixed>>} */
    public function listar(int $usuarioId, int $fazendaId, ?int $piqueteId, ?int $loteId, ?int $animalId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $consulta = DB::table('movimentos_pastagem as m')->where('m.fazenda_id', $fazendaId);
        if ($piqueteId !== null) {
            $consulta->where(function ($q) use ($piqueteId) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('movimento_pastagem_destinos as d')->whereColumn('d.movimento_id', 'm.id')->where('d.piquete_id', $piqueteId))
                    ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('movimento_pastagem_animais as l')->whereColumn('l.movimento_id', 'm.id')->where('l.piquete_origem_id', $piqueteId));
            });
        }
        if ($loteId !== null) {
            $consulta->where('m.lote_id', $loteId);
        }
        if ($animalId !== null) {
            $consulta->whereExists(fn ($s) => $s->selectRaw('1')->from('movimento_pastagem_animais as l')->whereColumn('l.movimento_id', 'm.id')->where('l.animal_id', $animalId));
        }

        $ids = $consulta->orderByDesc('m.data')->orderByDesc('m.id')->pluck('m.id')->map(fn ($id) => (int) $id)->all();
        $lidos = MovimentoLido::de($fazendaId, $ids);

        return ['movimentos' => array_map(fn ($id) => $lidos[$id], $ids)];
    }

    // ------------------------------------------------------------------ a seleção

    /**
     * O pedido de seleção, sem tocar no banco.
     *
     * @return array{tipo: string, lote_id: ?int, ids: ?array<int, int>, de_sem_piquete: bool, de_piquete_id: ?int}
     */
    private function pedidoDaSelecao(mixed $selecao): array
    {
        if (! is_array($selecao)) {
            throw new DomainException('Escolha os animais.');
        }

        if (($selecao['tipo'] ?? null) === 'lote') {
            return [
                'tipo' => 'lote', 'lote_id' => (int) ($selecao['lote_id'] ?? 0), 'ids' => null,
                'de_sem_piquete' => ! empty($selecao['de_sem_piquete']),
                'de_piquete_id' => ($selecao['de_piquete_id'] ?? null) !== null ? (int) $selecao['de_piquete_id'] : null,
            ];
        }
        if (($selecao['tipo'] ?? null) === 'animais') {
            $ids = collect(is_array($selecao['animal_ids'] ?? null) ? $selecao['animal_ids'] : [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($ids === []) {
                throw new DomainException('Escolha os animais.');
            }

            return ['tipo' => 'animais', 'lote_id' => null, 'ids' => $ids, 'de_sem_piquete' => false, 'de_piquete_id' => null];
        }

        throw new DomainException('Escolha os animais.');
    }

    /**
     * Trava e acha os animais da seleção (DAp15): o lote, os ids do lote e os animais só pela chave.
     * A fazenda, o lote, o status e o piquete se conferem em PHP, nas linhas travadas.
     *
     * @return array{tipo: string, lote_id: ?int, ids: ?array<int, int>, animais: Collection<int, object>}
     */
    private function travarSelecao(int $fazendaId, mixed $selecao): array
    {
        $pedido = $this->pedidoDaSelecao($selecao);
        $travas = app(Travas::class);

        if ($pedido['tipo'] === 'lote') {
            $loteId = $pedido['lote_id'];
            if ($travas->lote($fazendaId, $loteId) === null) {
                throw new DomainException('Lote não encontrado.');
            }
            $animais = $travas->animais($travas->idsDoLote($loteId))
                ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && (int) $a->lote_id === $loteId && $a->status === 'ativo');
            if ($pedido['de_sem_piquete']) {
                $animais = $animais->filter(fn ($a) => $a->piquete_id === null);
            }
            if ($pedido['de_piquete_id'] !== null) {
                $animais = $animais->filter(fn ($a) => $a->piquete_id !== null && (int) $a->piquete_id === $pedido['de_piquete_id']);
            }
        } else {
            $animais = $travas->animais($pedido['ids'])->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId);
        }

        return ['tipo' => $pedido['tipo'], 'lote_id' => $pedido['lote_id'], 'ids' => $pedido['ids'], 'animais' => $animais->sortBy('id')->values()];
    }

    /**
     * A seleção por animais sobre linhas que o chamador (o colocar no lote) já travou.
     *
     * @param  Collection<int, object>  $linhas
     * @return array{tipo: string, lote_id: ?int, ids: ?array<int, int>, animais: Collection<int, object>}
     */
    private function selecaoJaTravada(mixed $selecao, Collection $linhas): array
    {
        $pedido = $this->pedidoDaSelecao($selecao);

        return [
            'tipo' => 'animais', 'lote_id' => null, 'ids' => $pedido['ids'],
            'animais' => $linhas->filter(fn ($a) => in_array((int) $a->id, $pedido['ids'] ?? [], true))->sortBy('id')->values(),
        ];
    }

    /**
     * A seleção da prévia: as mesmas conferências, sem trava e sem transação.
     *
     * @return array{tipo: string, lote_id: ?int, ids: ?array<int, int>, animais: Collection<int, object>}
     */
    private function lerSelecao(int $fazendaId, mixed $selecao): array
    {
        $pedido = $this->pedidoDaSelecao($selecao);
        $consulta = DB::table('animais')->where('fazenda_id', $fazendaId);

        if ($pedido['tipo'] === 'lote') {
            if (! DB::table('lotes')->where('fazenda_id', $fazendaId)->where('id', $pedido['lote_id'])->exists()) {
                throw new DomainException('Lote não encontrado.');
            }
            $consulta->where('lote_id', $pedido['lote_id'])->where('status', 'ativo');
            if ($pedido['de_sem_piquete']) {
                $consulta->whereNull('piquete_id');
            }
            if ($pedido['de_piquete_id'] !== null) {
                $consulta->where('piquete_id', $pedido['de_piquete_id']);
            }
        } else {
            $consulta->whereIn('id', $pedido['ids']);
        }

        return ['tipo' => $pedido['tipo'], 'lote_id' => $pedido['lote_id'], 'ids' => $pedido['ids'], 'animais' => $consulta->orderBy('id')->get(self::COLUNAS_DO_ANIMAL)];
    }

    /** @return Collection<int, object> os animais ativos escolhidos, por id */
    private function validarSelecao(array $travada): Collection
    {
        if ($travada['ids'] !== null) {
            $achados = $travada['animais']->keyBy('id');
            foreach ($travada['ids'] as $id) {
                $animal = $achados->get($id);
                if (! $animal) {
                    throw new DomainException(RotuloDoAnimal::de(null, null, $id, true).' não está no rebanho.');
                }
                if ($animal->status !== 'ativo') {
                    throw new DomainException(RotuloDoAnimal::de($animal->sexo, $animal->categoria, $id, true).' não está mais no rebanho.');
                }
            }
        }
        if ($travada['animais']->isEmpty()) {
            throw new DomainException('Escolha os animais.');
        }

        return $travada['animais']->values();
    }

    // ------------------------------------------------------------------ os destinos

    /** @return array<int, int> os ids dos destinos do pedido, sem validar nada (a validação é do `resolverDestinos`) */
    private function idsDosDestinos(mixed $destinos): array
    {
        return is_array($destinos) ? array_map(fn ($d) => is_array($d) ? (int) ($d['piquete_id'] ?? 0) : 0, array_values($destinos)) : [];
    }

    /**
     * @param  ?Collection<int, Piquete>  $travados  os piquetes já travados (a gravação); nulo na prévia, que lê sem trava
     * @return array<int, array{piquete: Piquete, quantidade: ?int, categoria: ?string}>
     */
    private function resolverDestinos(int $fazendaId, mixed $destinos, ?Collection $travados): array
    {
        if (! is_array($destinos) || $destinos === []) {
            throw new DomainException('Escolha o piquete para onde levar o gado.');
        }
        $destinos = array_values($destinos);
        $ids = $this->idsDosDestinos($destinos);

        $piquetes = ($travados ?? Piquete::where('fazenda_id', $fazendaId)->whereIn('id', $ids)->orderBy('id')->get())
            ->filter(fn ($p) => (int) $p->fazenda_id === $fazendaId)->keyBy('id');
        foreach ($ids as $id) {
            if (! $piquetes->has($id)) {
                throw new DomainException('Piquete não encontrado.');
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new DomainException('Escolha cada piquete uma vez só.');
        }

        $lista = [];
        foreach ($destinos as $i => $d) {
            $piquete = $piquetes->get($ids[$i]);
            if ($piquete->arquivado_em !== null) {
                throw new DomainException('O '.PiqueteNaFrase::de($piquete->nome).' está arquivado: reative antes de levar gado.');
            }

            $frase = 'Informe quantos animais vão para o '.PiqueteNaFrase::de($piquete->nome).'.';
            $quantidade = $d['quantidade'] ?? null;
            $categoria = $d['categoria'] ?? null;
            if (is_string($quantidade) && ctype_digit($quantidade)) {
                $quantidade = (int) $quantidade;
            }
            if ($quantidade === null) {
                if ($categoria !== null || $i !== count($destinos) - 1) {
                    throw new DomainException($frase);
                }
            } elseif (! is_int($quantidade) || $quantidade < 1) {
                throw new DomainException($frase);
            }
            if ($categoria !== null && (! is_string($categoria) || ! in_array($categoria, self::CATEGORIAS, true))) {
                throw new DomainException($frase);
            }

            $lista[] = ['piquete' => $piquete, 'quantidade' => $quantidade, 'categoria' => $categoria];
        }

        return $lista;
    }

    // ------------------------------------------------------------------ o plano

    /**
     * Quem vai para cada destino: pela ordem dos destinos, os de menor id entre os que sobraram
     * (da categoria, se houver). Quem já está no destino que lhe cabe não se move.
     *
     * @param  Collection<int, object>  $animais
     * @param  array<int, array{piquete: Piquete, quantidade: ?int, categoria: ?string}>  $destinos
     * @return ?array{destinos: array<int, array{piquete: Piquete, levados: Collection, movem: Collection}>, ficam: Collection}
     */
    private function planejar(Collection $animais, array $destinos, string $data, bool $noLote, bool $nuloSeNinguemSeMove): ?array
    {
        $sobra = $animais->sortBy('id')->values();
        $planos = [];

        foreach ($destinos as $d) {
            $candidatos = $d['categoria'] === null ? $sobra : $sobra->where('categoria', $d['categoria'])->values();
            if ($d['quantidade'] === null) {
                $levados = $sobra;
            } else {
                if ($d['quantidade'] > $candidatos->count()) {
                    $n = $candidatos->count();
                    $nome = $d['categoria'] === null
                        ? ($n === 1 ? 'animal' : 'animais')
                        : ($n === 1 ? RotuloDoAnimal::singularDaCategoria($d['categoria']) : RotuloDoAnimal::pluralDaCategoria($d['categoria']));
                    throw new DomainException("Só há {$n} {$nome} ".($noLote ? 'no lote.' : 'entre os escolhidos.'));
                }
                $levados = $candidatos->take($d['quantidade'])->values();
            }
            $idsLevados = $levados->pluck('id')->flip();
            $sobra = $sobra->reject(fn ($a) => $idsLevados->has($a->id))->values();

            $planos[] = [
                'piquete' => $d['piquete'], 'levados' => $levados,
                'movem' => $levados->filter(fn ($a) => (int) $a->piquete_id !== (int) $d['piquete']->id || $a->piquete_id === null)->values(),
            ];
        }

        $movem = collect($planos)->flatMap(fn ($p) => $p['movem']->pluck('id'))->flip();
        if ($movem->isEmpty()) {
            if ($nuloSeNinguemSeMove) {
                return null;
            }
            throw new DomainException(count($destinos) === 1
                ? 'Esses animais já estão no '.PiqueteNaFrase::de($destinos[0]['piquete']->nome).'.'
                : 'Esses animais já estão onde você escolheu.');
        }

        $this->conferirData($animais->filter(fn ($a) => $movem->has($a->id)), $data);

        return ['destinos' => $planos, 'ficam' => $animais->reject(fn ($a) => $movem->has($a->id))->values()];
    }

    /** A data não pode ser antes da chegada (FD2, `data_entrada`) nem do último movimento não desfeito de algum animal que se move. */
    private function conferirData(Collection $quemSeMove, string $data): void
    {
        $ultimas = DB::table('movimento_pastagem_animais as l')
            ->join('movimentos_pastagem as m', 'm.id', '=', 'l.movimento_id')
            ->whereIn('l.animal_id', $quemSeMove->pluck('id')->all())->whereNull('m.desfeito_em')
            ->selectRaw('l.animal_id as animal_id, MAX(m.data) as ultima')->groupBy('l.animal_id')->pluck('ultima', 'animal_id');

        foreach ($quemSeMove->sortBy('id') as $a) {
            // Quem se move está ativo: só a chegada conta (E4-A1.10b).
            $entrada = ($a->data_entrada ?? null) === null ? null : substr((string) $a->data_entrada, 0, 10);
            if ($entrada !== null && $data < $entrada) {
                $chegou = Carbon::parse($entrada)->format('d/m/Y');
                throw new DomainException(RotuloDoAnimal::de($a->sexo, $a->categoria, (int) $a->id, true)." chegou à fazenda em {$chegou}. A data não pode ser antes disso.");
            }

            $ultima = $ultimas->get($a->id);
            if ($ultima !== null && substr((string) $ultima, 0, 10) > $data) {
                $quando = Carbon::parse(substr((string) $ultima, 0, 10))->format('d/m/Y');
                throw new DomainException(RotuloDoAnimal::de($a->sexo, $a->categoria, (int) $a->id, true)." foi movido em {$quando}. A data não pode ser antes disso.");
            }
        }
    }

    /**
     * O descanso de cada destino que recebe gente, conferido na data (INV-040): [descanso, dias_vazio, prazo].
     *
     * @return array<int, array{0: string, 1: ?int, 2: ?int}>
     */
    private function descansos(int $fazendaId, array $plano, string $data): array
    {
        $recebem = array_values(array_filter($plano['destinos'], fn ($d) => $d['movem']->isNotEmpty()));
        $linhas = LinhaDoTempoDoPiquete::naData($fazendaId, array_map(fn ($d) => (int) $d['piquete']->id, $recebem), $data);

        $resultado = [];
        foreach ($recebem as $d) {
            $p = $d['piquete'];
            $linha = $linhas[(int) $p->id];
            $prazo = $p->dias_descanso === null ? null : (int) $p->dias_descanso;

            // Quem sai no mesmo movimento não conta como saída: a entrada vale antes da saída do dia.
            if ($linha['ocupantes'] > 0) {
                $resultado[(int) $p->id] = ['ja_ocupado', null, $prazo];
            } elseif (! $linha['ja_recebeu']) {
                $resultado[(int) $p->id] = ['primeira_entrada', null, $prazo];
            } else {
                $dias = SituacaoDoPiquete::dias($linha['vazio_desde'], $data) ?? 0;
                $resultado[(int) $p->id] = $prazo === null
                    ? ['sem_prazo', $dias, null]
                    : [$dias >= $prazo ? 'cumprido' : 'interrompido', $dias, $prazo];
            }
        }

        return $resultado;
    }

    // ------------------------------------------------------------------ por dentro

    /**
     * A situação à mão que o movimento abriu volta, se o piquete continua sem situação. Os piquetes já vêm travados.
     *
     * @return array<int, array{piquete_id: int, situacao_manual: string, situacao_manual_desde: string}>
     */
    private function devolverSituacoes(int $fazendaId, int $usuarioId, int $movimentoId, string $chave, Collection $piquetes): array
    {
        $destinos = DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimentoId)->pluck('piquete_id')->all();
        $reabertos = DB::table('piquete_historico')->where('fazenda_id', $fazendaId)->where('tipo', 'reaberto')
            ->whereIn('piquete_id', $destinos)->orderBy('piquete_id')->orderBy('id')->get();

        $devolvidas = [];
        foreach ($reabertos as $linha) {
            $alteracoes = json_decode((string) $linha->alteracoes, true);
            if ((int) ($alteracoes['movimento_id'] ?? 0) !== $movimentoId) {
                continue;
            }
            $piquete = $piquetes->get((int) $linha->piquete_id);
            if (! $piquete || $piquete->situacao_manual !== null) {
                continue;
            }
            $situacao = $alteracoes['situacao_manual'][0] ?? null;
            $desde = $alteracoes['situacao_manual_desde'][0] ?? null;
            if ($situacao === null || $desde === null) {
                continue;
            }

            $piquete->forceFill(['situacao_manual' => $situacao, 'situacao_manual_desde' => $desde])->save();
            PiqueteHistorico::create([
                'fazenda_id' => $fazendaId, 'piquete_id' => $piquete->id, 'usuario_id' => $usuarioId, 'tipo' => 'situacao',
                'alteracoes' => [
                    'situacao_manual' => [null, $situacao],
                    'situacao_manual_desde' => [null, $desde],
                    'movimento_desfeito_id' => $movimentoId,
                ],
                'chave_idempotencia' => "{$chave}:situacao:{$piquete->id}",
            ]);
            $devolvidas[] = ['piquete_id' => (int) $piquete->id, 'situacao_manual' => $situacao, 'situacao_manual_desde' => $desde];
        }

        return $devolvidas;
    }

    private function categoriaDaConta(?string $categoria): string
    {
        return in_array($categoria, self::CATEGORIAS, true) ? $categoria : 'sem_categoria';
    }

    /** @return array{reenvio_detectado: bool, movimento: array<string, mixed>} */
    private function resposta(int $fazendaId, int $movimentoId, bool $reenvio): array
    {
        return ['reenvio_detectado' => $reenvio, 'movimento' => MovimentoLido::de($fazendaId, [$movimentoId])[$movimentoId]];
    }

    private function movimentoDaChave(int $fazendaId, string $chave): ?MovimentoPastagem
    {
        return MovimentoPastagem::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    /** O movimento que o desfazer desta chave desfez (o evento é a marca da chave). */
    private function desfeitoDaChave(int $fazendaId, string $chave): ?int
    {
        $payload = DB::table('eventos_dominio')->where('fazenda_id', $fazendaId)->where('tipo', 'movimento_pastagem_desfeito')
            ->where('chave_idempotencia', $chave.':evento')->value('payload');

        return $payload === null ? null : (int) (json_decode((string) $payload, true)['movimento_id'] ?? 0);
    }

    private function chave(mixed $chave): string
    {
        if (! is_string($chave) || trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        return $chave;
    }

    private function dia(mixed $data, HojeDaFazenda $hoje): string
    {
        if (! is_string($data) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || Carbon::createFromFormat('Y-m-d', $data)->format('Y-m-d') !== $data) {
            throw new DomainException('Informe a data.');
        }
        if ($data > $hoje->data()) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        return $data;
    }
}
