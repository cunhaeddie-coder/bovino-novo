<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Lote;
use App\Models\LoteHistorico;
use App\Models\LoteOperacao;
use App\Services\Campo\RelatosDoAlvo;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\UltimoPeso;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E4 (DA10): o lote agrupa animais e nada mais. Formar, mexer ou desfazer um
 * lote nunca muda o custo de ninguém; quantidade, soma e média são lidas dos
 * animais ativos do lote, nunca guardadas (lotes.qtd_animais e
 * lotes.custo_aquisicao não são lidas nem gravadas aqui).
 *
 * Cada ação é uma transação com uma linha em lote_historico (que é também a
 * idempotência, UNIQUE(fazenda_id, chave_idempotencia)) e um evento. Ordem fixa
 * de travas (DAp15), todas pela ajuda `Travas` e só pela chave: lote primeiro,
 * animais depois (ordem de id), e, no "levar", os piquetes por último. Fazenda,
 * status e lote_id se conferem em PHP, nas linhas travadas.
 *
 * Nenhuma leitura comum antes da última trava: a releitura da chave de idempotência
 * é leitura comum, nunca lockForUpdate (trava de intervalo no índice único, deadlock),
 * e só vem quando a conferência falha ou depois das travas. A foto do REPEATABLE READ
 * nasce na primeira leitura sem trava, e antes das travas não enxergaria o que o outro
 * pedido gravou.
 */
class LoteService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function criar(int $usuarioId, int $fazendaId, string $nome, array $animalIds, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
            return $existente;
        }

        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 80) {
            throw new DomainException('O lote precisa de um nome de 1 a 80 caracteres.');
        }
        $animalIds = $this->idsDosAnimais($animalIds);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $nome, $animalIds, $chaveIdempotencia) {
                // Trava os animais ANTES de inserir o lote. Se algum já não está livre,
                // pode ser o mesmo pedido que outra requisição acabou de gravar (a
                // linha do histórico é a idempotência): nada foi gravado aqui ainda,
                // então devolve o reenvio; senão, recusa.
                $livres = $this->travarAnimaisLivres($fazendaId, $animalIds);
                if ($livres->count() !== count($animalIds)) {
                    // Releitura comum, nunca lockForUpdate (trava de intervalo, deadlock; DA10),
                    // depois da última trava: a fotografia do REPEATABLE READ nasce na primeira
                    // leitura sem trava e antes disso não enxergaria o outro pedido.
                    if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
                        return $existente;
                    }
                    throw new DomainException('Um ou mais animais não são ativos desta fazenda e sem lote — nenhum efeito parcial aplicado.');
                }

                $lote = Lote::create(['fazenda_id' => $fazendaId, 'nome' => $nome]);
                Animal::whereIn('id', $animalIds)->update(['lote_id' => $lote->id]);

                $this->gravar($usuarioId, $fazendaId, $lote, 'criado', $animalIds, $chaveIdempotencia, 'lote_criado', ['nome' => $nome]);

                return ['reenvio_detectado' => false, 'lote' => $lote->fresh()];
            });
        } catch (QueryException $e) {
            return $this->reenvioOuErro($e, $fazendaId, $chaveIdempotencia);
        }
    }

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function colocar(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia, ?int $levarParaPiqueteId = null): array
    {
        return $this->mexer($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, 'colocados', $levarParaPiqueteId);
    }

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function tirar(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia): array
    {
        return $this->mexer($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, 'retirados');
    }

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function desfazer(int $usuarioId, int $fazendaId, int $loteId, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
            return $existente;
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $chaveIdempotencia) {
                // Todos os animais que apontam para o lote, em qualquer situação (nenhum animal
                // fica apontando para lote desfeito), travados pela consulta do D3 com o lote já travado.
                $travas = app(Travas::class);
                $lote = $this->travarLote($fazendaId, $loteId);
                $ids = $travas->idsDoLote($lote->id);
                // Releitura comum, nunca lockForUpdate: travar a chave que ainda não existe pega uma
                // trava de intervalo no índice único e dá deadlock (DA10). Vem depois da última
                // trava: a fotografia do REPEATABLE READ nasce na primeira leitura sem trava, e
                // antes dela não enxergaria o que o outro pedido gravou.
                if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
                    return $existente;
                }
                $this->garantirVivo($lote);

                Animal::whereIn('id', $ids)->update(['lote_id' => null]);
                $lote->update(['desfeito_em' => now()]);

                $this->gravar($usuarioId, $fazendaId, $lote, 'desfeito', $ids, $chaveIdempotencia, 'lote_desfeito');

                return ['reenvio_detectado' => false, 'lote' => $lote->fresh()];
            });
        } catch (QueryException $e) {
            return $this->reenvioOuErro($e, $fazendaId, $chaveIdempotencia);
        }
    }

    /**
     * E4-A4.05 (LP13, LP14): leva os animais escolhidos do lote para um lote novo. Quem manda é o lote da rota (a origem).
     * Travas: o lote, depois os animais escolhidos, em ordem de id; as conferências em PHP, nas linhas travadas.
     *
     * @param  int[]  $animalIds
     * @return array{reenvio_detectado: bool, operacao: LoteOperacao}
     */
    public function dividir(int $usuarioId, int $fazendaId, int $loteId, string $nome, array $animalIds, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->operacaoPelaChave($fazendaId, $chaveIdempotencia, 'dividir', $loteId)) {
            return $existente;
        }

        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 80) {
            throw new DomainException('O lote precisa de um nome de 1 a 80 caracteres.');
        }
        $animalIds = $this->idsDosAnimais($animalIds);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $nome, $animalIds, $chaveIdempotencia) {
                $travas = app(Travas::class);
                $lote = $travas->lotes([$loteId])->get($loteId);
                if (! $lote || (int) $lote->fazenda_id !== $fazendaId) {
                    throw new DomainException('Lote não encontrado nesta fazenda.');
                }
                $linhas = $travas->animais($animalIds);
                $confere = $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo' && $a->lote_id !== null && (int) $a->lote_id === (int) $lote->id)->count() === count($animalIds);
                if ($lote->desfeito_em !== null || ! $confere) {
                    // Releitura comum depois das travas, nunca lockForUpdate (DA10).
                    if ($existente = $this->operacaoPelaChave($fazendaId, $chaveIdempotencia, 'dividir', $loteId)) {
                        return $existente;
                    }
                    $this->garantirVivo($lote);
                    throw new DomainException('Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
                }

                $novo = Lote::create(['fazenda_id' => $fazendaId, 'nome' => $nome]);
                Animal::whereIn('id', $animalIds)->update(['lote_id' => $novo->id]);
                $operacao = LoteOperacao::create([
                    'fazenda_id' => $fazendaId, 'tipo' => 'dividir', 'lote_origem_id' => $lote->id, 'lote_destino_id' => $novo->id,
                    'animal_ids' => $animalIds, 'usuario_id' => $usuarioId, 'chave_idempotencia' => $chaveIdempotencia,
                ]);
                $this->gravarDaOperacao($usuarioId, $fazendaId, $operacao, ['dividido', 'veio_da_divisao'], 'lote_dividido', "lote-operacao-{$operacao->id}", $animalIds, ['nome' => $nome]);

                return ['reenvio_detectado' => false, 'operacao' => $operacao];
            });
        } catch (QueryException $e) {
            return $this->operacaoOuErro($e, $fazendaId, $chaveIdempotencia, 'dividir', $loteId);
        }
    }

    /**
     * E4-A4.05 (LP13, LP14): o lote da rota recebe todos os animais do outro lote, em qualquer situação, e o outro fica desfeito.
     * Travas: os dois lotes em ordem de id, depois os animais do outro lote, em ordem de id.
     *
     * @return array{reenvio_detectado: bool, operacao: LoteOperacao}
     */
    public function juntar(int $usuarioId, int $fazendaId, int $loteId, int $outroLoteId, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->operacaoPelaChave($fazendaId, $chaveIdempotencia, 'juntar', $loteId)) {
            return $existente;
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $outroLoteId, $chaveIdempotencia) {
                $travas = app(Travas::class);
                $lotes = $travas->lotes([$loteId, $outroLoteId]);
                $lote = $lotes->get($loteId);
                $outro = $lotes->get($outroLoteId);
                if (! $lote || (int) $lote->fazenda_id !== $fazendaId) {
                    throw new DomainException('Lote não encontrado nesta fazenda.');
                }
                $confere = $outro && (int) $outro->fazenda_id === $fazendaId && $outro->id !== $lote->id && $outro->desfeito_em === null;
                if ($lote->desfeito_em !== null || ! $confere) {
                    if ($existente = $this->operacaoPelaChave($fazendaId, $chaveIdempotencia, 'juntar', $loteId)) {
                        return $existente;
                    }
                    $this->garantirVivo($lote);
                    throw new DomainException('Escolha outro lote para juntar.');
                }

                $animalIds = $travas->idsDoLote($outro->id);
                Animal::whereIn('id', $animalIds)->update(['lote_id' => $lote->id]);
                $outro->update(['desfeito_em' => now()]);
                $operacao = LoteOperacao::create([
                    'fazenda_id' => $fazendaId, 'tipo' => 'juntar', 'lote_origem_id' => $lote->id, 'lote_destino_id' => $outro->id,
                    'animal_ids' => $animalIds, 'usuario_id' => $usuarioId, 'chave_idempotencia' => $chaveIdempotencia,
                ]);
                $this->gravarDaOperacao($usuarioId, $fazendaId, $operacao, ['juntou', 'foi_juntado'], 'lotes_juntados', "lote-operacao-{$operacao->id}", $animalIds);

                return ['reenvio_detectado' => false, 'operacao' => $operacao];
            });
        } catch (QueryException $e) {
            return $this->operacaoOuErro($e, $fazendaId, $chaveIdempotencia, 'juntar', $loteId);
        }
    }

    /**
     * A linha do histórico de cada lado da operação (a do lado da origem leva `:origem`, a do outro `:destino`) e o evento.
     * Serve ao dividir, ao juntar e aos dois desfazeres (`$base` muda). A transação e as travas são de quem chama.
     *
     * @param  array{0: string, 1: string}  $tipos  o tipo da linha da origem e o da linha do outro lote
     * @param  int[]  $animalIds
     */
    public function gravarDaOperacao(int $usuarioId, int $fazendaId, LoteOperacao $operacao, array $tipos, string $evento, string $base, array $animalIds, array $extra = []): void
    {
        foreach ([['origem', $operacao->lote_origem_id, $tipos[0]], ['destino', $operacao->lote_destino_id, $tipos[1]]] as [$lado, $loteId, $tipo]) {
            LoteHistorico::create([
                'fazenda_id' => $fazendaId,
                'lote_id' => $loteId,
                'usuario_id' => $usuarioId,
                'tipo' => $tipo,
                'animal_ids' => array_values($animalIds),
                'chave_idempotencia' => "{$base}:{$lado}",
                'lote_operacao_id' => $operacao->id,
            ]);
        }

        $this->registrarEvento($evento, $fazendaId, $base, array_merge([
            'tipo' => $evento, 'operacao_id' => $operacao->id, 'lote_id' => $operacao->lote_origem_id, 'outro_lote_id' => $operacao->lote_destino_id,
            'animal_ids' => array_values($animalIds), 'fazenda_id' => $fazendaId,
        ], $extra), $usuarioId);
    }

    /**
     * A resposta das três rotas da operação (LP13): a operação, o lote da rota e o outro, os dois como o resumo do lote, no estado de agora.
     *
     * @return array<string, mixed>
     */
    public function respostaDaOperacao(LoteOperacao $operacao, bool $reenvio): array
    {
        $hoje = HojeDaFazenda::de((int) $operacao->fazenda_id);
        $lotes = Lote::whereIn('id', [$operacao->lote_origem_id, $operacao->lote_destino_id])->get()->keyBy('id');

        return [
            'reenvio_detectado' => $reenvio,
            'operacao' => $this->operacaoParaLeitura($operacao, $this->desfeitaDe($operacao->id, $hoje)),
            'lote' => $this->resumoDe($lotes[$operacao->lote_origem_id]),
            'outro_lote' => $this->resumoDe($lotes[$operacao->lote_destino_id]),
        ];
    }

    // ---- leitura -----------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function listar(int $usuarioId, int $fazendaId, bool $incluirDesfeitos): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $lotes = Lote::where('fazenda_id', $fazendaId)
            ->when(! $incluirDesfeitos, fn ($q) => $q->whereNull('desfeito_em'))
            ->orderBy('id')->get();

        $somas = $this->somasDosLotes($lotes->pluck('id')->all());

        $piquetes = $this->piquetesDosLotes($lotes->pluck('id')->all());

        return $lotes->map(fn (Lote $lote) => $this->resumo($lote, $somas[$lote->id] ?? [], $piquetes[$lote->id] ?? ['piquetes' => [], 'sem_piquete' => 0]))->all();
    }

    /** @return array<string, mixed> */
    public function ler(int $usuarioId, int $fazendaId, int $loteId): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $lote = $this->buscarDaFazenda($fazendaId, $loteId);

        $resposta = $this->resumoDe($lote);

        $animais = DB::table('animais')->where('lote_id', $lote->id)->orderBy('id')->get();
        $nomesDosPiquetes = DB::table('piquetes')->whereIn('id', $animais->pluck('piquete_id')->filter()->unique()->all())->pluck('nome', 'id');
        $ativos = $animais->where('status', 'ativo');
        $ultimosPesos = UltimoPeso::de($ativos->pluck('id')->map(fn ($id) => (int) $id)->all());
        $resposta['animais'] = $ativos->map(fn ($a) => [
            'piquete' => $a->piquete_id === null ? null : ['id' => (int) $a->piquete_id, 'nome' => $nomesDosPiquetes[$a->piquete_id] ?? null],
            'id' => (int) $a->id,
            'sexo' => $a->sexo,
            'categoria' => $a->categoria,
            'raca' => $a->raca,
            'custo_aquisicao' => $this->dinheiro((float) $a->custo_aquisicao),
            'tipo_origem' => $a->tipo_origem,
            'ultimo_peso' => $ultimosPesos[(int) $a->id] ?? null,
        ])->values()->all();
        $resposta['sairam_do_rebanho'] = $animais->where('status', '!=', 'ativo')->map(fn ($a) => [
            'id' => (int) $a->id,
            'status' => $a->status,
            'data_saida' => $a->data_saida === null ? null : Carbon::parse($a->data_saida)->toDateString(),
        ])->values()->all();
        $linhas = LoteHistorico::with('usuario:id,nome')->where('lote_id', $lote->id)->orderByDesc('id')->get();
        $operacoes = $this->operacoesDoHistorico($linhas, HojeDaFazenda::de($fazendaId));
        $resposta['historico'] = $linhas->map(function (LoteHistorico $h) use ($lote, $operacoes) {
            $linha = [
                'tipo' => $h->tipo,
                'animal_ids' => $h->animal_ids,
                'usuario' => $h->usuario?->nome,
                'em' => $this->iso($h->created_at),
            ];
            if ($h->lote_operacao_id !== null) {
                $linha['operacao'] = $operacoes[$h->lote_operacao_id]($lote->id);
            }

            return $linha;
        })->all();
        // Pacote 7 (VC6 = A): os relatos do campo guardados sobre este lote entram no histórico, do mais novo ao mais antigo.
        $relatos = RelatosDoAlvo::de($fazendaId, 'lote', $lote->id);
        if ($relatos !== []) {
            $resposta['historico'] = collect($resposta['historico'])->concat($relatos)->sortByDesc(fn (array $l) => $l['em'] ?? '')->values()->all();
        }

        return $resposta;
    }

    /** Resposta das ações: o lote com quantidade, soma e média. @return array<string, mixed> */
    public function resumoDe(Lote $lote): array
    {
        return $this->resumo($lote, $this->somasDosLotes([$lote->id])[$lote->id] ?? [], $this->piquetesDosLotes([$lote->id])[$lote->id] ?? ['piquetes' => [], 'sem_piquete' => 0]);
    }

    // ---- por dentro ----------------------------------------------------------

    private function mexer(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia, string $tipo, ?int $levarParaPiqueteId = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
            return $existente;
        }
        $animalIds = $this->idsDosAnimais($animalIds);
        // DAr13: o horário da fazenda é lido antes da transação.
        $hoje = HojeDaFazenda::de($fazendaId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, $tipo, $levarParaPiqueteId, $hoje) {
                // DAp15: o lote, os animais pela chave e a conferência em PHP, nas linhas travadas.
                $lote = $this->travarLote($fazendaId, $loteId);
                $linhas = app(Travas::class)->animais($animalIds);
                $confere = $tipo === 'colocados'
                    ? $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo' && $a->lote_id === null)->count() === count($animalIds)
                    : $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo' && (int) $a->lote_id === (int) $lote->id && $a->lote_id !== null)->count() === count($animalIds);
                if ($lote->desfeito_em !== null || ! $confere) {
                    // Releitura comum, nunca lockForUpdate: travar a chave que ainda não existe pega uma
                    // trava de intervalo no índice único e dá deadlock (DA10). Só depois das travas: a
                    // fotografia do REPEATABLE READ nasce na primeira leitura sem trava, e antes dela não
                    // enxergaria o que o outro pedido gravou. Se foi o mesmo pedido, devolve o reenvio.
                    if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
                        return $existente;
                    }
                    $this->garantirVivo($lote);
                    throw new DomainException($tipo === 'colocados'
                        ? 'Um ou mais animais não são ativos desta fazenda e sem lote — nenhum efeito parcial aplicado.'
                        : 'Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
                }

                // O lote_id se grava antes de travar os piquetes (M5b): a gravação pode esperar a trava de
                // intervalo que o mover de um lote vizinho segura, e quem espera ali não segura piquete.
                Animal::whereIn('id', $animalIds)->update(['lote_id' => $tipo === 'colocados' ? $lote->id : null]);

                $travadas = null;
                if ($tipo === 'colocados' && $levarParaPiqueteId !== null) {
                    // Os piquetes: o do "levar" e o lugar atual dos colocados, numa consulta só.
                    $piquetes = app(Travas::class)->piquetes([$levarParaPiqueteId, ...$linhas->pluck('piquete_id')->filter()->map(fn ($id) => (int) $id)->all()]);
                    // Só vale piquete onde o lote tem animal ativo (DAp7, "No lote"): leitura comum, sem os colocados.
                    $estaLa = Animal::where('lote_id', $lote->id)->where('status', 'ativo')
                        ->where('piquete_id', $levarParaPiqueteId)->whereNotIn('id', $animalIds)->exists();
                    if (! $estaLa) {
                        throw new DomainException('Escolha um dos piquetes onde o lote está.');
                    }
                    $travadas = ['animais' => $linhas, 'piquetes' => $piquetes];
                }

                $this->gravar($usuarioId, $fazendaId, $lote, $tipo, $animalIds, $chaveIdempotencia, $tipo === 'colocados' ? 'lote_animais_colocados' : 'lote_animais_retirados');

                if ($levarParaPiqueteId !== null) {
                    // O "levar": mesma transação, data de hoje, só os que ainda não estão lá (nenhum: sem movimento).
                    app(MovimentoPastagemService::class)->moverNaTransacao($usuarioId, $fazendaId, [
                        'data' => $hoje->data(),
                        'selecao' => ['tipo' => 'animais', 'animal_ids' => $animalIds],
                        'destinos' => [['piquete_id' => $levarParaPiqueteId]],
                    ], "{$chaveIdempotencia}:levar", $hoje, true, $lote->id, levarDoLote: true, travadas: $travadas);
                }

                return ['reenvio_detectado' => false, 'lote' => $lote->fresh()];
            });
        } catch (QueryException $e) {
            return $this->reenvioOuErro($e, $fazendaId, $chaveIdempotencia);
        }
    }

    /** A operação da chave; a chave de outra operação (tipo ou lote diferente) é recusada. */
    /** @return array{reenvio_detectado: true, operacao: LoteOperacao}|null */
    private function operacaoPelaChave(int $fazendaId, string $chave, string $tipo, int $loteId): ?array
    {
        $operacao = LoteOperacao::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($operacao && ($operacao->tipo !== $tipo || (int) $operacao->lote_origem_id !== $loteId)) {
            throw new DomainException('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        }

        return $operacao ? ['reenvio_detectado' => true, 'operacao' => $operacao] : null;
    }

    private function operacaoOuErro(QueryException $e, int $fazendaId, string $chave, string $tipo, int $loteId): array
    {
        if ($e->getCode() === '23000' && ($existente = $this->operacaoPelaChave($fazendaId, $chave, $tipo, $loteId))) {
            return $existente;
        }

        throw $e;
    }

    /** @return array{em: string, por: ?string}|null */
    private function desfeitaDe(int $operacaoId, HojeDaFazenda $hoje): ?array
    {
        $desfazer = Desfazer::with('usuario:id,nome')->where('tipo', 'lote_operacao')->where('registro_id', $operacaoId)->first();

        return $desfazer ? ['em' => $hoje->diaDe($desfazer->created_at), 'por' => $desfazer->usuario?->nome] : null;
    }

    /** @return array{id: int, tipo: string, desfeita: array{em: string, por: ?string}|null} */
    private function operacaoParaLeitura(LoteOperacao $operacao, ?array $desfeita): array
    {
        return ['id' => (int) $operacao->id, 'tipo' => $operacao->tipo, 'desfeita' => $desfeita];
    }

    /**
     * Para cada operação que aparece no histórico, uma função que dá o objeto `operacao` da LP15 visto de um lote.
     *
     * @param  Collection<int, LoteHistorico>  $linhas
     * @return array<int, \Closure(int): array<string, mixed>>
     */
    private function operacoesDoHistorico(Collection $linhas, HojeDaFazenda $hoje): array
    {
        $ids = $linhas->pluck('lote_operacao_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $operacoes = LoteOperacao::whereIn('id', $ids)->get()->keyBy('id');
        $nomes = Lote::whereIn('id', $operacoes->pluck('lote_origem_id')->merge($operacoes->pluck('lote_destino_id'))->unique()->all())->pluck('nome', 'id');
        $desfeitas = Desfazer::with('usuario:id,nome')->where('tipo', 'lote_operacao')->whereIn('registro_id', $ids)->get()->keyBy('registro_id');

        $saida = [];
        foreach ($operacoes as $id => $operacao) {
            $desfazer = $desfeitas->get($id);
            $desfeita = $desfazer ? ['em' => $hoje->diaDe($desfazer->created_at), 'por' => $desfazer->usuario?->nome] : null;
            $saida[$id] = function (int $loteId) use ($operacao, $nomes, $desfeita): array {
                $outro = (int) $operacao->lote_origem_id === $loteId ? (int) $operacao->lote_destino_id : (int) $operacao->lote_origem_id;

                return [
                    'id' => (int) $operacao->id,
                    'tipo' => $operacao->tipo,
                    'outro_lote' => ['id' => $outro, 'nome' => $nomes[$outro] ?? null],
                    'desfeita' => $desfeita,
                ];
            };
        }

        return $saida;
    }

    /** Trava pela chave (ordem de id) e devolve, das linhas travadas, os animais ativos da fazenda e sem lote, entre os pedidos. */
    private function travarAnimaisLivres(int $fazendaId, array $animalIds): Collection
    {
        return app(Travas::class)->animais($animalIds)
            ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo' && $a->lote_id === null);
    }

    /** E4-A2.08 (LC2.2): o registro do lote na saída e na volta por transferência (`transferidos`, `voltaram`), com o lote já travado. */
    public function registrarDaTransferencia(int $usuarioId, int $fazendaId, Lote $lote, string $tipo, array $animalIds, string $chave, string $evento, array $extra = []): void
    {
        $this->gravar($usuarioId, $fazendaId, $lote, $tipo, $animalIds, $chave, $evento, $extra);
    }

    private function gravar(int $usuarioId, int $fazendaId, Lote $lote, string $tipo, array $animalIds, string $chave, string $evento, array $extra = []): void
    {
        LoteHistorico::create([
            'fazenda_id' => $fazendaId,
            'lote_id' => $lote->id,
            'usuario_id' => $usuarioId,
            'tipo' => $tipo,
            'animal_ids' => array_values($animalIds),
            'chave_idempotencia' => $chave,
        ]);

        $this->registrarEvento($evento, $fazendaId, $chave, array_merge([
            'tipo' => $evento, 'lote_id' => $lote->id, 'animal_ids' => array_values($animalIds), 'fazenda_id' => $fazendaId,
        ], $extra), $usuarioId);
    }

    private function travarLote(int $fazendaId, int $loteId): Lote
    {
        $lote = app(Travas::class)->lote($fazendaId, $loteId);
        if (! $lote) {
            throw new DomainException('Lote não encontrado nesta fazenda.');
        }

        return $lote;
    }

    private function buscarDaFazenda(int $fazendaId, int $loteId): Lote
    {
        $lote = Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->first();
        if (! $lote) {
            throw new DomainException('Lote não encontrado nesta fazenda.');
        }

        return $lote;
    }

    private function garantirVivo(Lote $lote): void
    {
        if ($lote->desfeito_em !== null) {
            throw new DomainException('Lote já desfeito.');
        }
    }

    /** @return array{reenvio_detectado: true, lote: Lote}|null */
    private function reenvio(int $fazendaId, string $chave): ?array
    {
        $historico = LoteHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();

        return $historico ? ['reenvio_detectado' => true, 'lote' => Lote::findOrFail($historico->lote_id)] : null;
    }

    private function reenvioOuErro(QueryException $e, int $fazendaId, string $chave): array
    {
        if ($e->getCode() === '23000' && ($existente = $this->reenvio($fazendaId, $chave))) {
            return $existente;
        }

        throw $e;
    }

    /** @return int[] ids únicos, em ordem */
    private function idsDosAnimais(array $animalIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $animalIds)));
        if ($ids === []) {
            throw new DomainException('Informe ao menos um animal.');
        }
        sort($ids);

        return $ids;
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }

    /**
     * A quantidade, a soma e quantos têm o custo estimado (valor de desmama, INV-021) ou pendente (INV-018) entre os ativos de cada lote.
     *
     * @param  int[]  $loteIds
     * @return array<int, array{qtd: int, total: float, estimados: int, pendentes: int}>
     */
    private function somasDosLotes(array $loteIds): array
    {
        $pendente = "tipo_origem = 'nascido_na_fazenda' AND categoria IS NOT NULL AND categoria <> 'bezerro' AND custo_aquisicao = 0 AND custo_e_estimativa = 0";

        return DB::table('animais')->whereIn('lote_id', $loteIds)->where('status', 'ativo')
            ->groupBy('lote_id')
            ->selectRaw("lote_id, COUNT(*) as qtd, SUM(custo_aquisicao) as total, SUM(CASE WHEN custo_e_estimativa = 1 THEN 1 ELSE 0 END) as estimados, SUM(CASE WHEN {$pendente} THEN 1 ELSE 0 END) as pendentes")
            ->get()->mapWithKeys(fn ($l) => [(int) $l->lote_id => ['qtd' => (int) $l->qtd, 'total' => (float) $l->total, 'estimados' => (int) $l->estimados, 'pendentes' => (int) $l->pendentes]])->all();
    }

    /** @return array<string, mixed> */
    private function resumo(Lote $lote, array $soma, array $pastagem): array
    {
        $qtd = (int) ($soma['qtd'] ?? 0);
        $total = round((float) ($soma['total'] ?? 0), 2);
        $estimados = (int) ($soma['estimados'] ?? 0);
        $pendentes = (int) ($soma['pendentes'] ?? 0);
        // INV-018: o valor pendente (custo 0) não conta na média; a média é dos animais que têm custo.
        $comCusto = $qtd - $pendentes;

        return [
            'id' => $lote->id,
            'nome' => $lote->nome,
            'desfeito_em' => $this->iso($lote->desfeito_em),
            'qtd_animais' => $qtd,
            'custo_total' => $this->dinheiro($total),
            'custo_medio' => $comCusto > 0 ? $this->dinheiro(round($total / $comCusto, 2)) : null,
            'custo_estimados' => $estimados,
            'custo_pendentes' => $pendentes,
            'piquetes' => $pastagem['piquetes'],
            'sem_piquete' => $pastagem['sem_piquete'],
        ];
    }

    /**
     * Onde está o gado ativo de cada lote, numa leitura só (sem consulta por lote).
     *
     * @param  int[]  $loteIds
     * @return array<int, array{piquetes: array<int, array{piquete_id: int, nome: string, quantidade: int}>, sem_piquete: int}>
     */
    private function piquetesDosLotes(array $loteIds): array
    {
        $linhas = DB::table('animais as a')
            ->leftJoin('piquetes as p', 'p.id', '=', 'a.piquete_id')
            ->whereIn('a.lote_id', $loteIds)->where('a.status', 'ativo')
            ->groupBy('a.lote_id', 'a.piquete_id', 'p.nome')
            ->selectRaw('a.lote_id, a.piquete_id, p.nome, COUNT(*) as qtd')
            ->get();

        $saida = [];
        foreach ($linhas as $l) {
            $saida[$l->lote_id] ??= ['piquetes' => [], 'sem_piquete' => 0];
            if ($l->piquete_id === null) {
                $saida[$l->lote_id]['sem_piquete'] = (int) $l->qtd;
            } else {
                $saida[$l->lote_id]['piquetes'][] = ['piquete_id' => (int) $l->piquete_id, 'nome' => $l->nome, 'quantidade' => (int) $l->qtd];
            }
        }
        foreach ($saida as &$item) {
            usort($item['piquetes'], fn ($x, $y) => [$y['quantidade'], $x['piquete_id']] <=> [$x['quantidade'], $y['piquete_id']]);
        }

        return $saida;
    }

    private function dinheiro(float $valor): string
    {
        return number_format($valor, 2, '.', '');
    }

    private function iso(?Carbon $momento): ?string
    {
        return $momento?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
