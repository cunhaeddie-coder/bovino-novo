<?php

namespace App\Services;

use App\Models\Sugestao;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SCHEMA-CONTRATO-SUPORTE-SUGESTOES-ADMIN.md — núcleo do Vertical 30
 * (Suporte/Sugestões/Admin), parte 1. `criar()`/`responder()` emitem
 * eventos que o `NotificacaoService` consome — primeiro vertical a
 * implementar `INV-015` de fato (a outra parte é avisada, não só a
 * confirmação manual já provada em Parceiros/Comissão).
 */
class SugestaoService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $sugestaoId): ?Sugestao
    {
        $sugestao = Sugestao::find($sugestaoId);
        if (! $sugestao) {
            return null;
        }

        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($sugestao->fazenda_id)) {
            return null;
        }

        return $sugestao;
    }

    public function criar(int $usuarioId, int $fazendaId, string $mensagem, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($mensagem) === '') {
            throw new DomainException('mensagem não pode ser vazia.');
        }

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Sugestao::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'sugestao' => $existente];
        }

        try {
            $sugestao = DB::transaction(function () use ($usuarioId, $fazendaId, $mensagem, $chaveIdempotencia) {
                $sugestao = Sugestao::create([
                    'fazenda_id' => $fazendaId,
                    'usuario_id' => $usuarioId,
                    'mensagem' => $mensagem,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('sugestao_criada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'sugestao_criada', 'sugestao_id' => $sugestao->id, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return $sugestao;
            });

            return ['reenvio_detectado' => false, 'sugestao' => $sugestao];
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'sugestao' => Sugestao::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    public function responder(int $administradorUsuarioId, int $sugestaoId, string $resposta): Sugestao
    {
        $this->garantirAdministrador($administradorUsuarioId);

        $sugestao = Sugestao::find($sugestaoId);
        if (! $sugestao) {
            throw new DomainException("Sugestão #{$sugestaoId} não encontrada.");
        }

        if (trim($resposta) === '') {
            throw new DomainException('resposta não pode ser vazia.');
        }

        // INV-065 — idempotente, mesmo padrão de liquidar()/confirmarConversao().
        if ($sugestao->resposta !== null) {
            return $sugestao;
        }

        DB::transaction(function () use ($administradorUsuarioId, $sugestao, $resposta) {
            $sugestao->update(['resposta' => $resposta, 'respondida_em' => now()]);

            $this->registrarEvento('sugestao_respondida', $sugestao->fazenda_id, "sugestao-{$sugestao->id}", [
                'tipo' => 'sugestao_respondida', 'sugestao_id' => $sugestao->id, 'fazenda_id' => $sugestao->fazenda_id,
            ], $administradorUsuarioId);
        });

        return $sugestao->fresh();
    }

    private function garantirAdministrador(int $usuarioId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->eh_administrador) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} não é administrador.");
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
