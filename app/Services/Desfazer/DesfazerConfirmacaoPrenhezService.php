<?php

namespace App\Services\Desfazer;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Desfazer;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\Travas;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A2b.02 (DE21, QD1 = A): desfazer o exame de prenhez lançado por engano. O exame não muda (INV-026): o desfazer é um fato novo,
 * a linha em `desfazeres` (tipo `confirmacao_prenhez`) e o evento `confirmacao_prenhez_desfeita`, na mesma transação. Nada segura o
 * exame (como a saúde): o parto previsto dele deixa de contar e o nascimento não depende dele.
 *
 * Ordem das travas: a vaca (lida fora da transação, porque não muda), depois o exame, depois a fazenda no evento.
 */
class DesfazerConfirmacaoPrenhezService
{
    use RegistraEventoDominio;

    /** @return array{{reenvio_detectado: bool, desfazer: Desfazer, marcacao: ConfirmacaoPrenhez}} */
    public function desfazer(int $usuarioId, int $fazendaId, int $registroId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $registroId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'confirmacao' => ConfirmacaoPrenhez::findOrFail($existente->registro_id)];
        }

        $hoje = HojeDaFazenda::de($fazendaId);

        $exameFora = ConfirmacaoPrenhez::where('id', $registroId)->where('fazenda_id', $fazendaId)->first();
        $animalIds = $exameFora === null ? [] : [(int) $exameFora->vaca_id];

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $registroId, $chave, $motivo, $hoje, $animalIds) {
                app(Travas::class)->animais($animalIds);

                $registro = ConfirmacaoPrenhez::where('id', $registroId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
                if (! $registro) {
                    throw new FazendaNaoEncontrada;
                }

                if ($jaDesfeito = Desfazer::where('tipo', 'confirmacao_prenhez')->where('registro_id', $registro->id)->first()) {
                    throw new DomainException('Este exame já foi desfeito em '.Carbon::createFromFormat('!Y-m-d', $hoje->diaDe($jaDesfeito->created_at))->format('d/m/Y').'.');
                }

                $detalhe = [
                    'vaca_id' => (int) $registro->vaca_id, 'resultado' => $registro->resultado,
                    'data_parto_estimada' => $registro->data_parto_estimada?->format('Y-m-d'),
                ];

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'confirmacao_prenhez',
                    'registro_id' => $registro->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => $detalhe,
                    'chave_idempotencia' => $chave,
                ]);

                $this->registrarEvento('confirmacao_prenhez_desfeita', $fazendaId, $chave, [
                    'tipo' => 'confirmacao_prenhez_desfeita', 'confirmacao_id' => $registro->id, 'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
                    'vaca_id' => (int) $registro->vaca_id, 'resultado' => $registro->resultado, 'data_parto_estimada' => $detalhe['data_parto_estimada'],
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'confirmacao' => $registro];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $registroId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'confirmacao' => ConfirmacaoPrenhez::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function pelaChave(int $fazendaId, string $chave, int $registroId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'confirmacao_prenhez' || (int) $existente->registro_id !== $registroId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
