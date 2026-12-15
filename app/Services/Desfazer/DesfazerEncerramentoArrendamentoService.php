<?php

namespace App\Services\Desfazer;

use App\Models\Arrendamento;
use App\Models\Desfazer;
use App\Models\EncerramentoArrendamento;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A3.07 (PA10): desfazer o encerramento do contrato. O encerramento não muda (INV-026): o desfazer é um fato novo, e "desfeito" se
 * lê de `desfazeres` (tipo `arrendamento_encerramento`). Tudo numa transação:
 *  - as parcelas que o encerramento cancelou (`forma_pagamento_ids`) voltam às contas a pagar (`cancelada_em = null`, só nelas): é o
 *    único caso em que uma parcela cancelada volta; o `liquidar` confere a trava da parcela (DE9) e já vê a volta;
 *  - a linha em `desfazeres` e o evento `encerramento_arrendamento_desfeito`.
 * Recusa o que já foi desfeito ("Este encerramento já foi desfeito em ...").
 *
 * Ordem das travas (a do encerrar): o encerramento, lido fora da transação (é imutável) para saber o contrato e as formas; o contrato;
 * o encerramento; as obrigações das formas em ordem de id; as formas em ordem de id; só então as leituras comuns (`desfazeres`); por
 * último, a trava compartilhada da fazenda, no evento.
 */
class DesfazerEncerramentoArrendamentoService
{
    use RegistraEventoDominio;

    /** @return array{reenvio_detectado: bool, desfazer: Desfazer, encerramento: EncerramentoArrendamento} */
    public function desfazer(int $usuarioId, int $fazendaId, int $encerramentoId, string $chave, ?string $motivo = null): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->pelaChave($fazendaId, $chave, $encerramentoId)) {
            return ['reenvio_detectado' => true, 'desfazer' => $existente, 'encerramento' => EncerramentoArrendamento::findOrFail($existente->registro_id)];
        }

        $previo = EncerramentoArrendamento::where('id', $encerramentoId)->where('fazenda_id', $fazendaId)->first();
        if (! $previo) {
            throw new DomainException('Encerramento não encontrado.');
        }

        $hoje = HojeDaFazenda::de($fazendaId);
        $formaIds = array_map('intval', $previo->forma_pagamento_ids ?? []);
        sort($formaIds);
        $obrigacaoIds = $formaIds === [] ? [] : DB::table('formas_pagamento')->whereIn('id', $formaIds)
            ->pluck('obrigacao_financeira_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $encerramentoId, $previo, $chave, $motivo, $hoje, $formaIds, $obrigacaoIds) {
                Arrendamento::where('id', $previo->arrendamento_id)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();
                $encerramento = EncerramentoArrendamento::where('id', $encerramentoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                if ($obrigacaoIds !== []) {
                    DB::table('obrigacoes_financeiras')->whereIn('id', $obrigacaoIds)->orderBy('id')->lockForUpdate()->get(['id']);
                }
                $formas = $formaIds === [] ? collect() : DB::table('formas_pagamento')->whereIn('id', $formaIds)->orderBy('id')->lockForUpdate()->get();

                // Com o contrato travado, ninguém mais desfaz este encerramento: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeito = Desfazer::where('tipo', 'arrendamento_encerramento')->where('registro_id', $encerramento->id)->first()) {
                    throw new DomainException('Este encerramento já foi desfeito em '.$this->dia($hoje->diaDe($jaDesfeito->created_at)).'.');
                }

                // Só volta a parcela que ainda está cancelada e sem pagamento (a cancelada não se paga: DE9).
                $voltam = $formas->filter(fn ($f) => $f->cancelada_em !== null && $f->pago_em === null)->values();
                $voltamIds = $voltam->pluck('id')->map(fn ($id) => (int) $id)->all();
                $valorVoltado = round((float) $voltam->sum('valor'), 2);

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'arrendamento_encerramento',
                    'registro_id' => $encerramento->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['forma_pagamento_ids' => $voltamIds],
                    'chave_idempotencia' => $chave,
                ]);

                if ($voltamIds !== []) {
                    DB::table('formas_pagamento')->whereIn('id', $voltamIds)->update(['cancelada_em' => null, 'updated_at' => now()]);
                }

                $this->registrarEvento('encerramento_arrendamento_desfeito', $fazendaId, $chave, [
                    'tipo' => 'encerramento_arrendamento_desfeito', 'arrendamento_id' => (int) $encerramento->arrendamento_id, 'encerramento_id' => $encerramento->id,
                    'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId, 'forma_pagamento_ids' => $voltamIds, 'valor_voltado' => $valorVoltado,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'desfazer' => $desfazer, 'encerramento' => $encerramento];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->pelaChave($fazendaId, $chave, $encerramentoId))) {
                return ['reenvio_detectado' => true, 'desfazer' => $existente, 'encerramento' => EncerramentoArrendamento::findOrFail($existente->registro_id)];
            }
            throw $e;
        }
    }

    private function dia(string $diaIso): string
    {
        return Carbon::createFromFormat('!Y-m-d', $diaIso)->format('d/m/Y');
    }

    private function pelaChave(int $fazendaId, string $chave, int $encerramentoId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'arrendamento_encerramento' || (int) $existente->registro_id !== $encerramentoId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
