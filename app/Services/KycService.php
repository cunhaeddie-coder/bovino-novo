<?php

namespace App\Services;

use App\Models\EmbargoIbama;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Support\DocumentoBrasileiro;
use DomainException;
use Illuminate\Database\QueryException;

/**
 * VERTICAL-KYC.md / SCHEMA-CONTRATO-KYC.md — núcleo do Vertical 23,
 * reaberto pelo Vertical 25 (Titular): Kyc é 1:1 com Titular, não mais com
 * Fazenda. submeter() não recebe mais documento/tipoDocumento — isso agora
 * vive só em Titular, declarado por TitularService::vincular() antes.
 * Decidido sempre de forma síncrona (achado de LAB-FA-028: sem etapa
 * manual intermediária). Corte mínimo: checksum de CPF/CNPJ (INV-048) +
 * tabela local de embargos IBAMA — sem Receita Federal, IE, selfie/Didit,
 * sem chamada de rede real.
 */
class KycService
{
    public function submeter(int $usuarioId, int $fazendaId): Kyc
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        $fazenda = Fazenda::with('titular')->findOrFail($fazendaId);
        if ($fazenda->titular_id === null) {
            throw new DomainException("{$fazenda->nomeNaFrase()} sem Titular vinculado — vincule antes de submeter KYC.");
        }

        $titular = $fazenda->titular;
        $checksumValido = $titular->tipo_documento === 'cpf'
            ? DocumentoBrasileiro::cpfValido($titular->documento)
            : DocumentoBrasileiro::cnpjValido($titular->documento);

        if (! $checksumValido) {
            return $this->upsertKyc($titular->id, [
                'status' => 'reprovado', 'motivo_reprovacao' => 'documento_invalido', 'verificado_em' => now(),
            ]);
        }

        // INV-048 — só situacao=ativo reprova; cancelado nunca bloqueia.
        $embargado = EmbargoIbama::where('documento', $titular->documento)->where('situacao', 'ativo')->exists();

        return $this->upsertKyc($titular->id, [
            'status' => $embargado ? 'reprovado' : 'aprovado',
            'motivo_reprovacao' => $embargado ? 'embargo_ibama' : null,
            'verificado_em' => now(),
        ]);
    }

    // Achado do Spike 007 Extensão 24 (14/09/2026): Kyc::updateOrCreate()
    // sozinho é um SELECT-então-INSERT/UPDATE sem lock — 2 submeter()
    // concorrentes pro mesmo Titular sem Kyc ainda podiam, em teoria, os
    // dois tentar INSERT, e o perdedor bateria em UNIQUE(titular_id) sem
    // captura. Corrigido por consistência com o padrão já estabelecido
    // (violacaoDeUnicidade + retry), nunca por suposição de domínio novo.
    private function upsertKyc(int $titularId, array $valores): Kyc
    {
        try {
            return Kyc::updateOrCreate(['titular_id' => $titularId], $valores);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                $kyc = Kyc::where('titular_id', $titularId)->firstOrFail();
                $kyc->update($valores);

                return $kyc->fresh();
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
