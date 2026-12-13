<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\TransferenciaAnimal;
use App\Models\TransferenciaFazenda;
use App\Support\HojeDaFazenda;
use App\Support\Rebanho\PresencaNoRebanho;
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
     * @param  int[]  $animalIds  animais individuais (nunca vinculados a um
     *                            Lote — VERTICAL-TRANSFERENCIA-FAZENDA.md §1)
     */
    public function transferir(int $usuarioId, int $fazendaOrigemId, int $fazendaDestinoId, array $animalIds, string $chaveIdempotencia): array
    {
        // Decisão do produtor (VERTICAL-TRANSFERENCIA-FAZENDA.md §1) — exige
        // relação com as DUAS Fazendas, mais estrita que o padrão de 1
        // Fazenda usado em Venda/Compra: aqui há 2 partes, mas nenhuma
        // "contraparte externa" (é o mesmo Titular).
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

        // INV-050 — só entre Fazendas do MESMO Titular, nunca nulo. Entre
        // Titulares diferentes (ou sem Titular), a regra original de
        // INV-022 continua valendo: sempre exige evento comercial formal.
        if ($fazendaOrigem->titular_id === null || $fazendaOrigem->titular_id !== $fazendaDestino->titular_id) {
            throw new DomainException(
                'Transferência sem evento comercial só é permitida entre Fazendas do mesmo Titular. '
                .'Fazendas sem Titular vinculado ou de Titulares diferentes precisam de uma Venda/Compra formal.'
            );
        }

        // O dia de saída é o da origem (DAr13, FU5), lido antes da transação.
        $horarioDaOrigem = HojeDaFazenda::de($fazendaOrigem);
        // O dia de chegada é o do destino (DAr13, "cada lado usa o horário dele"): é a `data_entrada` dos animais novos (DE6).
        $diaNoDestino = HojeDaFazenda::de($fazendaDestino)->data();

        try {
            return DB::transaction(function () use ($fazendaOrigemId, $fazendaDestinoId, $animalIds, $chaveIdempotencia, $horarioDaOrigem, $diaNoDestino) {
                // DAp15, regra 1: os animais travados só pela chave, em ordem de id; a fazenda se confere em PHP.
                $animaisOrigem = Animal::hydrate(
                    app(Travas::class)->animais(array_map('intval', $animalIds))
                        ->filter(fn ($a) => (int) $a->fazenda_id === $fazendaOrigemId)->map(fn ($a) => (array) $a)->values()->all()
                );

                $elegivel = $animaisOrigem->count() === count($animalIds)
                    && $animaisOrigem->every(fn (Animal $a) => $a->status === 'ativo' && $a->lote_id === null);

                if (! $elegivel) {
                    // Achado real, confirmado contra MySQL (Spike 007,
                    // extensão Vertical 26, Ataque Z) — mesma classe de bug
                    // já encontrada e corrigida em VendaService::registrar():
                    // uma transação CONCORRENTE com a MESMA
                    // chave_idempotencia pode ter transferido esses animais
                    // primeiro. Isso não é pedido inválido, é reenvio que
                    // perdeu a corrida pelo lock — sem esta checagem, o
                    // reenvio é rejeitado com uma DomainException crua em
                    // vez de reconhecido (SQLite nunca provou isso, porque
                    // lockForUpdate() é um no-op nesse driver).
                    $concorrente = TransferenciaFazenda::where('fazenda_origem_id', $fazendaOrigemId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();
                    if ($concorrente) {
                        return ['reenvio_detectado' => true, 'transferencia' => $concorrente];
                    }

                    if ($animaisOrigem->count() !== count($animalIds)) {
                        throw new DomainException('Um ou mais animais não pertencem à Fazenda de origem informada.');
                    }

                    // INV-051 — Animal de Lote fica fora do corte mínimo (a
                    // transferência de lote inteiro não foi definida; o custo já é do
                    // animal desde a E4, o motivo da recusa é outro). Tudo ou nada:
                    // um único animal inválido recusa a transferência
                    // inteira.
                    foreach ($animaisOrigem as $animal) {
                        if ($animal->status !== 'ativo') {
                            throw new DomainException("Animal #{$animal->id} não está ativo na Fazenda de origem (status atual: {$animal->status}).");
                        }
                        if ($animal->lote_id !== null) {
                            throw new DomainException("Animal #{$animal->id} pertence a um Lote — transferência de Lote fora do corte mínimo.");
                        }
                    }
                }

                // INV-072, do lado da saída: o dia da origem antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animaisOrigem->map(fn (Animal $a) => (object) $a->getAttributes()), $horarioDaOrigem->data());

                $transferencia = TransferenciaFazenda::create([
                    'fazenda_origem_id' => $fazendaOrigemId,
                    'fazenda_destino_id' => $fazendaDestinoId,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'data_transferencia' => now(),
                ]);

                $animaisDestino = [];
                foreach ($animaisOrigem as $animalOrigem) {
                    $animalOrigem->update(['status' => 'transferido', 'data_saida' => $horarioDaOrigem->data()]);

                    // Categoria/finalidade/mae_id/peso_nascimento não são
                    // herdados (VERTICAL-TRANSFERENCIA-FAZENDA.md §3.6/§7) —
                    // são atributos de manejo/genealogia local, não da
                    // identidade financeira do animal.
                    $animalDestino = Animal::create([
                        'fazenda_id' => $fazendaDestinoId,
                        'lote_id' => null,
                        'custo_aquisicao' => $animalOrigem->custo_aquisicao,
                        'status' => 'ativo',
                        'raca' => $animalOrigem->raca,
                        'sexo' => $animalOrigem->sexo,
                        'tipo_origem' => $animalOrigem->tipo_origem,
                        'data_entrada' => $diaNoDestino,
                    ]);

                    TransferenciaAnimal::create([
                        'transferencia_id' => $transferencia->id,
                        'animal_origem_id' => $animalOrigem->id,
                        'animal_destino_id' => $animalDestino->id,
                    ]);

                    $animaisDestino[] = $animalDestino;
                }

                // FD1 (DE7): as etapas abertas dos protocolos dos animais que saíram ficam "não feitas", pela transferência.
                SaidaDoRebanho::fecharProtocolos($animaisOrigem->pluck('id')->map(fn ($id) => (int) $id)->all(), $horarioDaOrigem->data(), 'transferencia', $transferencia->id);

                return [
                    'reenvio_detectado' => false,
                    'transferencia' => $transferencia,
                    'animais_origem' => $animaisOrigem->all(),
                    'animais_destino' => $animaisDestino,
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'transferencia' => TransferenciaFazenda::where('fazenda_origem_id', $fazendaOrigemId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
