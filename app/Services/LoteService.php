<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Lote;
use App\Models\LoteHistorico;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4 (DA10): o lote agrupa animais e nada mais. Formar, mexer ou desfazer um
 * lote nunca muda o custo de ninguém; quantidade, soma e média são lidas dos
 * animais ativos do lote, nunca guardadas (lotes.qtd_animais e
 * lotes.custo_aquisicao não são lidas nem gravadas aqui).
 *
 * Cada ação é uma transação com uma linha em lote_historico (que é também a
 * idempotência, UNIQUE(fazenda_id, chave_idempotencia)) e um evento. Ordem fixa
 * de travas: lote primeiro, animais depois (ordem de id), conferindo status e
 * lote_id sob a trava.
 *
 * A releitura da chave de idempotência dentro da transação é leitura comum, nunca
 * lockForUpdate (trava de intervalo no índice único, deadlock), e vem logo depois
 * da primeira trava, sem leitura comum antes dela.
 */
class LoteService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function criar(int $usuarioId, int $fazendaId, string $nome, array $animalIds, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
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
                    // logo depois da primeira trava: a fotografia do REPEATABLE READ nasce na
                    // primeira leitura sem trava e antes disso não enxergaria o outro pedido.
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
    public function colocar(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia): array
    {
        return $this->mexer($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, 'colocados');
    }

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function tirar(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia): array
    {
        return $this->mexer($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, 'retirados');
    }

    /** @return array{reenvio_detectado: bool, lote: Lote} */
    public function desfazer(int $usuarioId, int $fazendaId, int $loteId, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
            return $existente;
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $chaveIdempotencia) {
                $lote = $this->travarLote($fazendaId, $loteId);
                // Releitura comum, nunca lockForUpdate: travar a chave que ainda não existe pega uma
                // trava de intervalo no índice único e dá deadlock (DA10). Tem de vir depois da
                // primeira trava e antes de qualquer outra leitura comum: a fotografia do
                // REPEATABLE READ nasce na primeira leitura sem trava, e antes dela não enxergaria
                // o que o outro pedido gravou.
                if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
                    return $existente;
                }
                $this->garantirVivo($lote);

                // Todos os animais que apontam para o lote, em qualquer situação:
                // nenhum animal fica apontando para lote desfeito.
                $ids = Animal::where('lote_id', $lote->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
                Animal::whereIn('id', $ids)->update(['lote_id' => null]);
                $lote->update(['desfeito_em' => now()]);

                $this->gravar($usuarioId, $fazendaId, $lote, 'desfeito', $ids, $chaveIdempotencia, 'lote_desfeito');

                return ['reenvio_detectado' => false, 'lote' => $lote->fresh()];
            });
        } catch (QueryException $e) {
            return $this->reenvioOuErro($e, $fazendaId, $chaveIdempotencia);
        }
    }

    // ---- leitura -----------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function listar(int $usuarioId, int $fazendaId, bool $incluirDesfeitos): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        $lotes = Lote::where('fazenda_id', $fazendaId)
            ->when(! $incluirDesfeitos, fn ($q) => $q->whereNull('desfeito_em'))
            ->orderBy('id')->get();

        $somas = DB::table('animais')->whereIn('lote_id', $lotes->pluck('id'))->where('status', 'ativo')
            ->groupBy('lote_id')
            ->selectRaw('lote_id, COUNT(*) as qtd, SUM(custo_aquisicao) as total')
            ->get()->keyBy('lote_id');

        // custo_aquisicao: campo de transição, igual ao custo_total (a soma dos custos dos
        // animais ativos, nunca a coluna antiga). A tela Lotes de hoje o lê; o 4b o tira.
        return $lotes->map(function (Lote $lote) use ($somas) {
            $resumo = $this->resumo($lote, (int) ($somas[$lote->id]->qtd ?? 0), (float) ($somas[$lote->id]->total ?? 0));
            $resumo['custo_aquisicao'] = $resumo['custo_total'];

            return $resumo;
        })->all();
    }

    /** @return array<string, mixed> */
    public function ler(int $usuarioId, int $fazendaId, int $loteId): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $lote = $this->buscarDaFazenda($fazendaId, $loteId);

        $resposta = $this->resumoDe($lote);

        $animais = DB::table('animais')->where('lote_id', $lote->id)->orderBy('id')->get();
        $resposta['animais'] = $animais->where('status', 'ativo')->map(fn ($a) => [
            'id' => (int) $a->id,
            'sexo' => $a->sexo,
            'categoria' => $a->categoria,
            'raca' => $a->raca,
            'custo_aquisicao' => $this->dinheiro((float) $a->custo_aquisicao),
            'tipo_origem' => $a->tipo_origem,
        ])->values()->all();
        $resposta['sairam_do_rebanho'] = $animais->where('status', '!=', 'ativo')->map(fn ($a) => [
            'id' => (int) $a->id,
            'status' => $a->status,
            'data_saida' => $a->data_saida === null ? null : Carbon::parse($a->data_saida)->toDateString(),
        ])->values()->all();
        $resposta['historico'] = LoteHistorico::with('usuario:id,nome')->where('lote_id', $lote->id)->orderByDesc('id')->get()
            ->map(fn (LoteHistorico $h) => [
                'tipo' => $h->tipo,
                'animal_ids' => $h->animal_ids,
                'usuario' => $h->usuario?->nome,
                'em' => $this->iso($h->created_at),
            ])->all();

        return $resposta;
    }

    /** Resposta das ações: o lote com quantidade, soma e média. @return array<string, mixed> */
    public function resumoDe(Lote $lote): array
    {
        $ativos = DB::table('animais')->where('lote_id', $lote->id)->where('status', 'ativo');

        return $this->resumo($lote, (clone $ativos)->count(), (float) (clone $ativos)->sum('custo_aquisicao'));
    }

    // ---- por dentro ----------------------------------------------------------

    private function mexer(int $usuarioId, int $fazendaId, int $loteId, array $animalIds, string $chaveIdempotencia, string $tipo): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);
        $this->buscarDaFazenda($fazendaId, $loteId);

        if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
            return $existente;
        }
        $animalIds = $this->idsDosAnimais($animalIds);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $loteId, $animalIds, $chaveIdempotencia, $tipo) {
                $lote = $this->travarLote($fazendaId, $loteId);
                // Releitura comum, nunca lockForUpdate: travar a chave que ainda não existe pega uma
                // trava de intervalo no índice único e dá deadlock (DA10). Tem de vir depois da
                // primeira trava e antes de qualquer outra leitura comum: a fotografia do
                // REPEATABLE READ nasce na primeira leitura sem trava, e antes dela não enxergaria
                // o que o outro pedido gravou.
                if ($existente = $this->reenvio($fazendaId, $chaveIdempotencia)) {
                    return $existente;
                }
                $this->garantirVivo($lote);

                if ($tipo === 'colocados') {
                    $livres = $this->travarAnimaisLivres($fazendaId, $animalIds);
                    if ($livres->count() !== count($animalIds)) {
                        throw new DomainException('Um ou mais animais não são ativos desta fazenda e sem lote — nenhum efeito parcial aplicado.');
                    }
                    Animal::whereIn('id', $animalIds)->update(['lote_id' => $lote->id]);
                } else {
                    $achados = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $animalIds)
                        ->where('lote_id', $lote->id)->where('status', 'ativo')
                        ->orderBy('id')->lockForUpdate()->get();
                    if ($achados->count() !== count($animalIds)) {
                        throw new DomainException('Um ou mais animais não são ativos deste lote — nenhum efeito parcial aplicado.');
                    }
                    Animal::whereIn('id', $animalIds)->update(['lote_id' => null]);
                }

                $this->gravar($usuarioId, $fazendaId, $lote, $tipo, $animalIds, $chaveIdempotencia, $tipo === 'colocados' ? 'lote_animais_colocados' : 'lote_animais_retirados');

                return ['reenvio_detectado' => false, 'lote' => $lote->fresh()];
            });
        } catch (QueryException $e) {
            return $this->reenvioOuErro($e, $fazendaId, $chaveIdempotencia);
        }
    }

    /** Trava (ordem de id) e devolve os animais ativos da fazenda e sem lote, entre os pedidos. */
    private function travarAnimaisLivres(int $fazendaId, array $animalIds)
    {
        return Animal::where('fazenda_id', $fazendaId)->whereIn('id', $animalIds)
            ->where('status', 'ativo')->whereNull('lote_id')
            ->orderBy('id')->lockForUpdate()->get();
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
        ], $extra));
    }

    private function travarLote(int $fazendaId, int $loteId): Lote
    {
        $lote = Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->lockForUpdate()->first();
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

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    /** @return array<string, mixed> */
    private function resumo(Lote $lote, int $qtd, float $total): array
    {
        $total = round($total, 2);

        return [
            'id' => $lote->id,
            'nome' => $lote->nome,
            'desfeito_em' => $this->iso($lote->desfeito_em),
            'qtd_animais' => $qtd,
            'custo_total' => $this->dinheiro($total),
            'custo_medio' => $qtd > 0 ? $this->dinheiro(round($total / $qtd, 2)) : null,
        ];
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
