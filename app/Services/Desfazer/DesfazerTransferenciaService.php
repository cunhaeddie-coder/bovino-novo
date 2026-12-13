<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\TransferenciaFazenda;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\LoteService;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use App\Support\PiqueteNaFrase;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\Identificacao;
use App\Support\Rebanho\SaidaDoRebanho;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2.08 (RB5, DE5, DE13, desenho 8, INV-052): desfazer a transferência inteira. Os animais da origem reabrem UMA vez (a guarda do
 * `Animal` aceita `transferido` para `ativo` só com a linha em `desfazeres` da última transferência deles), voltam ao lote e ao piquete
 * de antes (o lote desfeito: sem lote e sem linha) e reabrem o protocolo que a saída fechou; os do destino ficam `desfeito`, no hoje do
 * destino. A transferência não muda (INV-026): o desfazer é um fato novo, com a `fazenda_id` da origem. Recusa, sem efeito, o fato no
 * destino a partir da chegada (o `FatoQueSegura` inteiro, `>=`), o piquete arquivado e o brinco que já é de outro ativo da origem.
 * Exige operar as duas fazendas; quem não opera e o registro que não existe dão a mesma recusa. A fazenda do pedido é uma das duas.
 *
 * Ordem das travas: as duas fazendas (compartilhadas), a transferência, os lotes, os animais da origem e do destino em ordem de id,
 * os piquetes; nenhuma depois do primeiro evento.
 */
class DesfazerTransferenciaService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, transferencia: TransferenciaFazenda} */
    public function desfazer(int $usuarioId, int $fazendaId, int $transferenciaId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        $visivel = TransferenciaFazenda::find($transferenciaId);
        if ($visivel === null || ! in_array($fazendaId, [(int) $visivel->fazenda_origem_id, (int) $visivel->fazenda_destino_id], true)) {
            throw new FazendaNaoEncontrada;
        }
        $origemId = (int) $visivel->fazenda_origem_id;
        $destinoId = (int) $visivel->fazenda_destino_id;
        app(Acesso::class)->garantirOperar($usuarioId, $origemId);
        app(Acesso::class)->garantirOperar($usuarioId, $destinoId);

        if ($existente = $this->pelaChave($origemId, $chave, $transferenciaId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'transferencia' => $visivel];
        }

        // O hoje de cada lado, antes da transação (DAr13).
        $hojeDaOrigem = HojeDaFazenda::de($origemId);
        $hojeDoDestino = HojeDaFazenda::de($destinoId);

        $linhas = DB::table('transferencia_animal')->where('transferencia_id', $transferenciaId)->orderBy('animal_origem_id')->get(['animal_origem_id', 'animal_destino_id', 'lote_id']);
        $idsDaOrigem = $linhas->pluck('animal_origem_id')->map(fn ($id) => (int) $id)->all();
        $idsDoDestino = $linhas->pluck('animal_destino_id')->map(fn ($id) => (int) $id)->all();
        $loteIds = $linhas->pluck('lote_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $origemId, $destinoId, $transferenciaId, $chave, $motivo, $hojeDaOrigem, $hojeDoDestino, $linhas, $idsDaOrigem, $idsDoDestino, $loteIds) {
                app(Travas::class)->fazendas([$origemId, $destinoId]);
                $transferencia = TransferenciaFazenda::where('id', $transferenciaId)->lockForUpdate()->first();
                if (! $transferencia) {
                    throw new FazendaNaoEncontrada;
                }

                $lotes = [];
                foreach ($loteIds as $loteId) {
                    if ($lote = app(Travas::class)->lote($origemId, $loteId)) {
                        $lotes[$loteId] = $lote;
                    }
                }
                $travados = app(Travas::class)->animais(array_merge($idsDaOrigem, $idsDoDestino))->keyBy('id');

                if ($jaDesfeita = Desfazer::where('tipo', 'transferencia')->where('registro_id', $transferencia->id)->first()) {
                    throw new DomainException('Esta transferência já foi desfeita em '.Carbon::createFromFormat('!Y-m-d', $hojeDaOrigem->diaDe($jaDesfeita->created_at))->format('d/m/Y').'.');
                }

                $diaDaChegada = substr((string) $transferencia->data, 0, 10);
                $fato = FatoQueSegura::primeiro($idsDoDestino, $diaDaChegada);
                if ($fato !== null) {
                    $nome = (string) DB::table('fazendas')->where('id', $destinoId)->value('nome');
                    throw new RecusaPorFato(FraseDoFato::daTransferencia($fato, $nome), $fato);
                }

                foreach ($idsDoDestino as $id) {
                    if (($travados[$id]->status ?? null) !== 'ativo') {
                        throw new DomainException('Um ou mais animais desta transferência já não estão no destino: nenhum efeito foi aplicado.');
                    }
                }
                foreach ($idsDaOrigem as $id) {
                    if (($travados[$id]->status ?? null) !== 'transferido') {
                        throw new DomainException('Um ou mais animais desta transferência já não estão transferidos: nenhum efeito foi aplicado.');
                    }
                }

                $piquetes = app(Travas::class)->piquetes(collect($idsDaOrigem)->map(fn ($id) => $travados[$id]->piquete_id)->filter()->all());
                foreach ($idsDaOrigem as $id) {
                    $linha = $travados[$id];
                    $piquete = $piquetes->get($linha->piquete_id);
                    if ($piquete !== null && $piquete->arquivado_em !== null) {
                        $nome = PiqueteNaFrase::de($piquete->nome);
                        throw new DomainException(RotuloDoAnimal::de($linha->sexo, $linha->categoria, $id, true)." volta para o {$nome}, que está arquivado: reative o {$nome} antes de desfazer a transferência.");
                    }
                    if ($linha->identificacao !== null && $linha->identificacao !== '') {
                        Identificacao::conferirLivre($origemId, (string) $linha->identificacao, $id);
                    }
                }

                // A linha do desfazer nasce antes: é ela que a guarda do `Animal` lê para reabrir o transferido.
                $desfazer = Desfazer::create([
                    'fazenda_id' => $origemId,
                    'tipo' => 'transferencia',
                    'registro_id' => $transferencia->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['animal_origem_ids' => $idsDaOrigem, 'animal_destino_ids' => $idsDoDestino],
                    'chave_idempotencia' => $chave,
                ]);

                $voltaramAoLote = [];
                foreach ($linhas as $l) {
                    $loteId = $l->lote_id === null ? null : (int) $l->lote_id;
                    // O lote desfeito não recebe ninguém (nenhum animal aponta para lote desfeito).
                    $volta = $loteId !== null && isset($lotes[$loteId]) && $lotes[$loteId]->desfeito_em === null ? $loteId : null;
                    Animal::findOrFail((int) $l->animal_origem_id)->update(['status' => 'ativo', 'data_saida' => null, 'lote_id' => $volta]);
                    if ($volta !== null) {
                        $voltaramAoLote[$volta][] = (int) $l->animal_origem_id;
                    }
                }
                foreach ($idsDoDestino as $id) {
                    Animal::findOrFail($id)->update(['status' => 'desfeito', 'data_saida' => $hojeDoDestino->data()]);
                }

                foreach ($voltaramAoLote as $loteId => $ids) {
                    app(LoteService::class)->registrarDaTransferencia($usuarioId, $origemId, $lotes[$loteId], 'voltaram', $ids, "transferencia-{$transferencia->id}-volta-lote-{$loteId}", 'lote_animais_voltaram', ['transferencia_id' => $transferencia->id]);
                }

                SaidaDoRebanho::reabrirProtocolos('transferencia', (int) $transferencia->id);

                $payload = [
                    'tipo' => 'transferencia_desfeita', 'transferencia_id' => $transferencia->id, 'desfazer_id' => $desfazer->id,
                    'fazenda_origem_id' => $origemId, 'fazenda_destino_id' => $destinoId,
                    'animal_origem_ids' => $idsDaOrigem, 'animal_destino_ids' => $idsDoDestino,
                ];
                $this->registrarEvento('transferencia_desfeita', $origemId, $chave, $payload, $usuarioId);
                $this->registrarEvento('transferencia_desfeita', $destinoId, $chave, $payload, $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'transferencia' => $transferencia];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                if ($existente = $this->pelaChave($origemId, $chave, $transferenciaId)) {
                    return ['reenvio_detectado' => true, 'desfazer' => $existente, 'transferencia' => TransferenciaFazenda::findOrFail($transferenciaId)];
                }
                // O UNIQUE do brinco pegou o que a conferência não viu (LC2.6): a mesma frase.
                foreach (DB::table('animais')->whereIn('id', $idsDaOrigem)->whereNotNull('identificacao')->orderBy('id')->get(['id', 'identificacao']) as $a) {
                    Identificacao::conferirLivre($origemId, (string) $a->identificacao, (int) $a->id);
                }
            }
            throw $e;
        }
    }

    private function pelaChave(int $origemId, string $chave, int $transferenciaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $origemId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'transferencia' || (int) $existente->registro_id !== $transferenciaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
