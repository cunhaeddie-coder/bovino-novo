<?php

namespace App\Services\Desfazer;

use App\Models\Desfazer;
use App\Models\SeparacaoVenda;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\Rebanho\VoltaDoCancelamento;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * E4-A5.10 (SV4 = A): desfazer o cancelamento da separação. O cancelamento não muda: o desfazer é um fato novo (`desfazeres`, tipo
 * `separacao_cancelamento`, uma linha por cancelamento desfeito) e a separação volta a `aberta`, com os mesmos animais e o mesmo valor.
 * Recusa, com o fato e a frase da FSV1, o animal que entrou numa GTA, noutra separação, em venda ou saiu do rebanho.
 * Ordem das travas (LSV10): a separação, depois os animais, e a fazenda por último, no evento.
 */
class DesfazerCancelamentoSeparacaoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, separacao: SeparacaoVenda} */
    public function desfazer(int $usuarioId, int $separacaoId, string $chave, ?string $motivo = null): array
    {
        $previa = SeparacaoVenda::find($separacaoId);
        app(Acesso::class)->garantirOperarRegistro($usuarioId, $previa?->fazenda_id);
        $fazendaId = (int) $previa->fazenda_id;

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
        if ($existente = $this->pelaChave($fazendaId, $chave, $separacaoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'separacao' => SeparacaoVenda::findOrFail($separacaoId)];
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $separacaoId, $chave, $motivo) {
                $separacao = SeparacaoVenda::where('id', $separacaoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();
                if ($separacao->status !== 'cancelada') {
                    throw new DomainException('Esta separação não está cancelada.');
                }

                VoltaDoCancelamento::conferir(app(Travas::class)->animais(array_map('intval', $separacao->animal_ids)), $fazendaId);

                $ocorrencia = Desfazer::where('tipo', 'separacao_cancelamento')->where('registro_id', $separacao->id)->count() + 1;
                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'separacao_cancelamento',
                    'registro_id' => $separacao->id,
                    'ocorrencia' => $ocorrencia,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['cancelada_em' => $separacao->cancelada_em?->toDateTimeString(), 'motivo_cancelamento' => $separacao->motivo_cancelamento],
                    'chave_idempotencia' => $chave,
                ]);

                $separacao->update(['status' => 'aberta', 'cancelada_em' => null, 'motivo_cancelamento' => null]);

                $this->registrarEvento('separacao_cancelamento_desfeito', $fazendaId, $chave, [
                    'tipo' => 'separacao_cancelamento_desfeito', 'separacao_venda_id' => $separacao->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'separacao' => $separacao->fresh()];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $separacaoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'separacao' => SeparacaoVenda::findOrFail($separacaoId)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $separacaoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'separacao_cancelamento' || (int) $existente->registro_id !== $separacaoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
