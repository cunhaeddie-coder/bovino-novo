<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\TransferenciaAnimal;
use App\Models\TransferenciaFazenda;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\ReservaDeVenda;
use App\Support\Rebanho\SaidaDoRebanho;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SCHEMA-CONTRATO-TRANSFERENCIA-FAZENDA.md — núcleo do Vertical 26. Formaliza
 * em código a exceção nova de INV-022 (VERTICAL-TITULAR.md): mover um Animal
 * entre Fazendas do MESMO Titular é reorganização interna, nunca gera
 * receita/CPV/imposto. Mesmo padrão de Compra/Marketplace: o animal na
 * Fazenda destino é um registro NOVO, nunca a mesma linha com fazenda_id
 * trocado.
 */
class TransferenciaFazendaService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $transferenciaId): ?TransferenciaFazenda
    {
        $transferencia = TransferenciaFazenda::find($transferenciaId);
        if (! $transferencia) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $transferencia->fazenda_origem_id, Papel::QUEM_OPERA)
            && ! app(Acesso::class)->temPapel($usuarioId, $transferencia->fazenda_destino_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $transferencia;
    }

    /**
     * E4-A2.08 (RB5, DE8, LC2.22 a LC2.25). O dia é um só (`$dia`, ou o hoje mais antigo das duas fazendas quando não vem): é a
     * `data_saida` da origem e a `data_entrada` do destino, e não passa do hoje de nenhuma das duas (DAr13, cada lado no horário
     * dele). Vai junto a categoria, a finalidade, o sexo, a raça, o nome, a identificação, o custo e a mãe (quando ela já está no
     * destino ou vai junto). O animal de lote sai do lote (a linha guarda o lote de antes e o lote ganha o registro) e chega sem
     * lote; o piquete fica na origem. A identificação que já é de outro ativo do destino recusa o pedido inteiro (LC2.6).
     *
     * Ordem das travas: as duas fazendas (compartilhadas, em ordem de id), os lotes dos animais, os animais em ordem de id; nenhuma
     * depois do primeiro evento.
     *
     * @param  int[]  $animalIds  animais da fazenda de origem, de lote ou não
     */
    public function transferir(int $usuarioId, int $fazendaOrigemId, int $fazendaDestinoId, array $animalIds, string $chaveIdempotencia, ?string $dia = null): array
    {
        // Decisão do produtor (VERTICAL-TRANSFERENCIA-FAZENDA.md §1) — exige relação com as DUAS Fazendas.
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaOrigemId);
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaDestinoId);

        if ($fazendaOrigemId === $fazendaDestinoId) {
            throw new DomainException('Fazenda de origem e destino não podem ser a mesma.');
        }

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = TransferenciaFazenda::where('fazenda_origem_id', $fazendaOrigemId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'transferencia' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma Transferência precisa de pelo menos um animal.');
        }

        $fazendaOrigem = Fazenda::findOrFail($fazendaOrigemId);
        $fazendaDestino = Fazenda::findOrFail($fazendaDestinoId);

        // INV-050 — só entre Fazendas do MESMO Titular, nunca nulo.
        if ($fazendaOrigem->titular_id === null || $fazendaOrigem->titular_id !== $fazendaDestino->titular_id) {
            throw new DomainException(
                "A {$fazendaDestino->nomeNaFrase()} é de outro titular. Só se transfere entre fazendas do mesmo titular: para levar os animais para lá, lance uma venda."
            );
        }

        // O hoje de cada lado, lido antes da transação (DAr13). O dia não passa do hoje de nenhuma das duas (LC2.22).
        $hojeDaOrigem = HojeDaFazenda::de($fazendaOrigem)->data();
        $hojeDoDestino = HojeDaFazenda::de($fazendaDestino)->data();
        $dia = $dia === null ? min($hojeDaOrigem, $hojeDoDestino) : PresencaNoRebanho::diaDoFato($dia);
        if ($dia > $hojeDaOrigem || $dia > $hojeDoDestino) {
            throw new DomainException('A data não pode ser depois de hoje.');
        }

        // Os lotes dos animais, lidos antes da transação: travam-se primeiro (o lote vem antes dos animais).
        $loteIds = DB::table('animais')->whereIn('id', array_map('intval', $animalIds))->where('fazenda_id', $fazendaOrigemId)
            ->whereNotNull('lote_id')->distinct()->pluck('lote_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaOrigemId, $fazendaDestinoId, $animalIds, $chaveIdempotencia, $dia, $loteIds) {
                app(Travas::class)->fazendas([$fazendaOrigemId, $fazendaDestinoId]);
                $lotes = [];
                foreach ($loteIds as $loteId) {
                    if ($lote = app(Travas::class)->lote($fazendaOrigemId, $loteId)) {
                        $lotes[$loteId] = $lote;
                    }
                }

                // DAp15, regra 1: os animais travados só pela chave, em ordem de id; a fazenda se confere em PHP.
                $animaisOrigem = Animal::hydrate(
                    app(Travas::class)->animais(array_map('intval', $animalIds))
                        ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaOrigemId)->map(fn ($a) => (array) $a)->values()->all()
                );

                $elegivel = $animaisOrigem->count() === count(array_unique(array_map('intval', $animalIds)))
                    && $animaisOrigem->every(fn (Animal $a) => $a->status === 'ativo');

                if (! $elegivel) {
                    // Reenvio que perdeu a corrida pelo lock (Spike 007, Ataque Z): reconhece, não recusa.
                    $concorrente = TransferenciaFazenda::where('fazenda_origem_id', $fazendaOrigemId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();
                    if ($concorrente) {
                        return ['reenvio_detectado' => true, 'transferencia' => $concorrente];
                    }

                    if ($animaisOrigem->count() !== count(array_unique(array_map('intval', $animalIds)))) {
                        throw new DomainException('Um ou mais animais não pertencem à Fazenda de origem informada.');
                    }

                    foreach ($animaisOrigem as $animal) {
                        if ($animal->status !== 'ativo') {
                            throw new DomainException("Animal #{$animal->id} não está ativo na Fazenda de origem (status atual: {$animal->status}).");
                        }
                    }
                }

                // O lote que o animal tinha ao ler é o que está travado: se mudou no meio, recusa para tentar de novo.
                if ($animaisOrigem->contains(fn (Animal $a) => $a->lote_id !== null && ! isset($lotes[(int) $a->lote_id]))) {
                    throw new DomainException('Um ou mais animais mudaram de lote durante o pedido: nenhum efeito foi aplicado.');
                }

                // DE18 (SV2 = A): o animal separado para venda ou na GTA emitida não sai pela transferência.
                ReservaDeVenda::conferir($animaisOrigem->map(fn (Animal $a) => (object) $a->getAttributes()));

                // INV-072, do lado da saída: o dia antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animaisOrigem->map(fn (Animal $a) => (object) $a->getAttributes()), $dia);

                // RB6 (LC2.6): o brinco que já é de outro ativo do destino recusa o pedido inteiro.
                foreach ($animaisOrigem as $animal) {
                    if ($animal->identificacao !== null && $animal->identificacao !== '') {
                        Identificacao::conferirLivre($fazendaDestinoId, (string) $animal->identificacao, null, (string) DB::table('fazendas')->where('id', $fazendaDestinoId)->value('nome'));
                    }
                }

                $transferencia = TransferenciaFazenda::create([
                    'fazenda_origem_id' => $fazendaOrigemId,
                    'fazenda_destino_id' => $fazendaDestinoId,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'data_transferencia' => now(),
                    'data' => $dia,
                ]);

                $animaisDestino = [];
                $destinoDe = [];
                $doLote = [];
                foreach ($animaisOrigem as $animalOrigem) {
                    $loteDeAntes = $animalOrigem->lote_id;
                    if ($loteDeAntes !== null) {
                        $doLote[(int) $loteDeAntes][] = (int) $animalOrigem->id;
                    }
                    $animalOrigem->update(['status' => 'transferido', 'data_saida' => $dia, 'lote_id' => null]);

                    $animalDestino = Animal::create([
                        'fazenda_id' => $fazendaDestinoId,
                        'lote_id' => null,
                        'custo_aquisicao' => $animalOrigem->custo_aquisicao,
                        'custo_e_estimativa' => $animalOrigem->custo_e_estimativa,
                        'status' => 'ativo',
                        'raca' => $animalOrigem->raca,
                        'sexo' => $animalOrigem->sexo,
                        'categoria' => $animalOrigem->categoria,
                        'finalidade' => $animalOrigem->finalidade,
                        'nome' => $animalOrigem->nome,
                        'identificacao' => $animalOrigem->identificacao,
                        // LC2.40 (QR3, A): a marca de futuro touro ou de rufião vai junto; a origem nunca a perde, então o desfazer não a muda.
                        'funcao_reprodutiva' => $animalOrigem->funcao_reprodutiva,
                        'tipo_origem' => $animalOrigem->tipo_origem,
                        'data_entrada' => $dia,
                    ]);

                    TransferenciaAnimal::create([
                        'transferencia_id' => $transferencia->id,
                        'animal_origem_id' => $animalOrigem->id,
                        'animal_destino_id' => $animalDestino->id,
                        'lote_id' => $loteDeAntes,
                    ]);

                    $animaisDestino[] = $animalDestino;
                    $destinoDe[(int) $animalOrigem->id] = $animalDestino;
                }

                // A mãe (RB5): só quando ela vai junto ou já está no destino, vinda por outra transferência.
                foreach ($animaisOrigem as $animalOrigem) {
                    if ($animalOrigem->mae_id === null) {
                        continue;
                    }
                    $maeNoDestino = isset($destinoDe[(int) $animalOrigem->mae_id])
                        ? (int) $destinoDe[(int) $animalOrigem->mae_id]->id
                        : $this->maeJaNoDestino((int) $animalOrigem->mae_id, $fazendaDestinoId);
                    if ($maeNoDestino !== null) {
                        $destinoDe[(int) $animalOrigem->id]->update(['mae_id' => $maeNoDestino]);
                    }
                }

                // O lote ganha o registro da saída (LC2.2), um por lote.
                foreach ($lotes as $loteId => $lote) {
                    $deste = $doLote[$loteId] ?? [];
                    if ($deste !== []) {
                        app(LoteService::class)->registrarDaTransferencia($usuarioId, $fazendaOrigemId, $lote, 'transferidos', $deste, "transferencia-{$transferencia->id}-lote-{$loteId}", 'lote_animais_transferidos', ['transferencia_id' => $transferencia->id]);
                    }
                }

                // FD1 (DE7): as etapas abertas dos protocolos dos animais que saíram ficam "não feitas", pela transferência.
                SaidaDoRebanho::fecharProtocolos($animaisOrigem->pluck('id')->map(fn ($id) => (int) $id)->all(), $dia, 'transferencia', $transferencia->id);

                $pares = $animaisOrigem->map(fn (Animal $a) => ['origem' => (int) $a->id, 'destino' => (int) $destinoDe[(int) $a->id]->id])->values()->all();
                $this->registrarEvento('transferencia_enviada', $fazendaOrigemId, $chaveIdempotencia, [
                    'tipo' => 'transferencia_enviada', 'transferencia_id' => $transferencia->id, 'fazenda_origem_id' => $fazendaOrigemId,
                    'fazenda_destino_id' => $fazendaDestinoId, 'data' => $dia, 'animais' => $pares,
                ], $usuarioId);
                $this->registrarEvento('transferencia_recebida', $fazendaDestinoId, $chaveIdempotencia, [
                    'tipo' => 'transferencia_recebida', 'transferencia_id' => $transferencia->id, 'fazenda_origem_id' => $fazendaOrigemId,
                    'fazenda_destino_id' => $fazendaDestinoId, 'data' => $dia, 'animais' => $pares,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'transferencia' => $transferencia,
                    'animais_origem' => $animaisOrigem->all(),
                    'animais_destino' => $animaisDestino,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                if ($existente = TransferenciaFazenda::where('fazenda_origem_id', $fazendaOrigemId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
                    return ['reenvio_detectado' => true, 'transferencia' => $existente];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', array_map('intval', $animalIds))->whereNotNull('identificacao')->orderBy('id')->get(['identificacao']) as $a) {
                    Identificacao::conferirLivre($fazendaDestinoId, (string) $a->identificacao, null, (string) DB::table('fazendas')->where('id', $fazendaDestinoId)->value('nome'));
                }
            }
            throw $e;
        }
    }

    /** O animal do destino que é a mãe (a transferida antes para a mesma fazenda, ainda ativa e sem desfazer), ou nulo. */
    private function maeJaNoDestino(int $maeOrigemId, int $fazendaDestinoId): ?int
    {
        $id = DB::table('transferencia_animal as t')
            ->join('transferencias_fazenda as f', 'f.id', '=', 't.transferencia_id')
            ->join('animais as a', 'a.id', '=', 't.animal_destino_id')
            ->where('t.animal_origem_id', $maeOrigemId)->where('f.fazenda_destino_id', $fazendaDestinoId)->where('a.status', 'ativo')
            ->orderByDesc('t.id')->value('t.animal_destino_id');

        return $id === null ? null : (int) $id;
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
