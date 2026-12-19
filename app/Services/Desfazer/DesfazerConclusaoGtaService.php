<?php

namespace App\Services\Desfazer;

use App\Models\Desfazer;
use App\Models\Gta;
use App\Models\Venda;
use App\Services\Acesso;
use App\Services\Concerns\RegistraEventoDominio;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * E4-A5.04 (GT1, DE18, LSV2 a LSV10): desfazer a conclusão da GTA, UMA vez. Tudo numa transação:
 *  - a venda da GTA é anulada pelo caminho de dentro do anular (`VendaService::anularPelaGta`, DE10): os animais voltam ao rebanho, as
 *    parcelas a receber ainda abertas são canceladas e a Carteira lança a diferença. Recusa a venda com parcela a prazo recebida noutro
 *    dia (frase do desenho 14, com o fato `forma_pagamento`);
 *  - a GTA volta a `emitida`, com `venda_id` e `data_conclusao` nulos (a guarda do modelo só deixa esta saída a quem a faz aqui);
 *  - a linha em `desfazeres` (tipo `gta_conclusao`, ocorrência 1: o "uma vez" é o UNIQUE do banco) e o evento `gta_conclusao_desfeita`.
 * Depois, a GTA reaberta se conclui de novo (a venda `{chave}:venda-2`) ou se cancela.
 *
 * Ordem das travas (LSV10): a GTA; depois a ordem do anular (a versão, a cadeia, as parcelas, os animais, os piquetes); a trava
 * compartilhada da fazenda por último, no primeiro evento.
 */
class DesfazerConclusaoGtaService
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

        $hoje = HojeDaFazenda::de($fazendaId);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $gtaId, $chave, $motivo, $hoje) {
                $gta = Gta::where('id', $gtaId)->where('fazenda_id', $fazendaId)->lockForUpdate()->firstOrFail();

                // Com a GTA travada, ninguém mais desfaz esta conclusão: as leituras comuns daqui em diante já veem o último commit.
                if ($jaDesfeita = Desfazer::where('tipo', 'gta_conclusao')->where('registro_id', $gta->id)->first()) {
                    throw new DomainException('Não dá para desfazer de novo: a conclusão desta GTA já foi desfeita uma vez, em '.$this->dia($hoje->diaDe($jaDesfeita->created_at)).'. Para acertar o valor, use "Corrigir o valor" na venda.');
                }
                if ($gta->status !== 'concluida' || $gta->venda_id === null) {
                    throw new DomainException("Desfazer a conclusão exige a GTA concluída (atual: {$gta->status}).");
                }

                $vendaDeAntes = (int) $gta->venda_id;
                $diaDaConclusao = Carbon::parse((string) Venda::findOrFail($vendaDeAntes)->data_venda)->format('Y-m-d');
                $atual = $this->versaoAtual($vendaDeAntes);
                $anulacao = app(VendaService::class)->anularPelaGta($usuarioId, $atual, "{$chave}:venda", $hoje)['venda'];

                $desfazer = Desfazer::create([
                    'fazenda_id' => $fazendaId,
                    'tipo' => 'gta_conclusao',
                    'registro_id' => $gta->id,
                    'ocorrencia' => 1,
                    'usuario_id' => $usuarioId,
                    'motivo' => $motivo !== null && trim($motivo) !== '' ? $motivo : null,
                    'detalhe' => ['venda_id' => $vendaDeAntes, 'anulacao_id' => (int) $anulacao->id, 'dia_da_conclusao' => $diaDaConclusao],
                    'chave_idempotencia' => $chave,
                ]);

                $gta->update(['status' => 'emitida', 'venda_id' => null, 'data_conclusao' => null]);

                $this->registrarEvento('gta_conclusao_desfeita', $fazendaId, $chave, [
                    'tipo' => 'gta_conclusao_desfeita', 'gta_id' => $gta->id, 'venda_id' => $vendaDeAntes, 'anulacao_id' => (int) $anulacao->id,
                    'desfazer_id' => $desfazer->id, 'fazenda_id' => $fazendaId,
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

    /** A versão atual da cadeia da venda (a correção do valor cria versões novas; a GTA guarda a raiz). */
    private function versaoAtual(int $raizId): int
    {
        $id = $raizId;
        while (($proxima = Venda::where('venda_original_id', $id)->value('id')) !== null) {
            $id = (int) $proxima;
        }

        return $id;
    }

    private function dia(string $diaIso): string
    {
        return Carbon::createFromFormat('!Y-m-d', $diaIso)->format('d/m/Y');
    }

    private function pelaChave(int $fazendaId, string $chave, int $gtaId): ?Desfazer
    {
        $existente = Desfazer::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
        if ($existente && ($existente->tipo !== 'gta_conclusao' || (int) $existente->registro_id !== $gtaId)) {
            throw new DomainException('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        }

        return $existente;
    }
}
