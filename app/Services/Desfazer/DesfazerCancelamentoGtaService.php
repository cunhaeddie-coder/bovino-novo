<?php

namespace App\Services\Desfazer;

use App\Models\Desfazer;
use App\Models\Gta;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\Rebanho\VoltaDoCancelamento;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * E4-A5.10 (SV4 = A): desfazer o cancelamento da GTA. O cancelamento não muda: o desfazer é um fato novo (`desfazeres`, tipo
 * `gta_cancelamento`, uma linha por cancelamento desfeito) e a GTA volta a `emitida`, com os mesmos animais e o mesmo valor.
 * Recusa, com o fato e a frase da FSV1, o animal que entrou noutra GTA, noutra separação, em venda ou saiu do rebanho.
 * Ordem das travas (LSV10): a GTA, depois os animais, e a fazenda por último, no evento.
 */
class DesfazerCancelamentoGtaService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, gta: Gta} */
    public function desfazer(int $usuarioId, int $gtaId, string $chave, ?string $motivo = null): array
    {
        $previa = Gta::find($gtaId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $previa?->fazenda_id);
        $fazendaId = (int) $previa->fazenda_id;

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        if ($existente = $this->pelaChave($fazendaId, $chave, $gtaId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'gta' => Gta::findOrFail($gtaId)];
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $gtaId, $chave, $motivo) {
                $gta = Gta::where('id', $gtaId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();
                if ($gta->status !== 'cancelada') {
                    throw new DomainException('Esta GTA não está cancelada.');
                }

                VoltaDoCancelamento::conferir(app(Travas::class)->animais(array_map('intval', $gta->animal_ids)), $fazendaId);

                $ocorrencia = Desfazer::where('tipo', 'gta_cancelamento')->where('registro_id', $gta->id)->count() + 1;
                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'gta_cancelamento',
                    'registro_id' => $gta->id,
                    'ocorrencia' => $ocorrencia,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['cancelada_em' => $gta->cancelada_em?->toDateTimeString(), 'motivo_cancelamento' => $gta->motivo_cancelamento],
                    'chave_idempotencia' => $chave,
                ]);

                $gta->update(['status' => 'emitida', 'cancelada_em' => null, 'motivo_cancelamento' => null]);

                $this->registrarEvento('gta_cancelamento_desfeito', $fazendaId, $chave, [
                    'tipo' => 'gta_cancelamento_desfeito', 'gta_id' => $gta->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'gta' => $gta->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $gtaId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'gta' => Gta::findOrFail($gtaId)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $gtaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'gta_cancelamento' || (int) $existente->registro_id !== $gtaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
