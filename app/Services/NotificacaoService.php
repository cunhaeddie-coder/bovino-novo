<?php

namespace App\Services;

use App\Models\ConversaSuporte;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Notificacao;
use App\Models\Sugestao;
use App\Support\MotivoDaSuspensao;
use Illuminate\Database\QueryException;

/**
 * SCHEMA-CONTRATO-SUPORTE-SUGESTOES-ADMIN.md §4 — chamado só por
 * OutboxService::processar(). Idempotência sob reprocessamento do mesmo
 * evento via UNIQUE(sugestao_id, tipo)/UNIQUE(conversa_suporte_id, tipo) +
 * catch(QueryException), mesmo padrão de LancamentoService::
 * processarLiquidacao() (Vertical 27).
 */
class NotificacaoService
{
    private function nomeDaFazenda(int $fazendaId): string
    {
        return Fazenda::findOrFail($fazendaId)->nomeNaFrase();
    }

    public function processarSugestaoCriada(EventoDominio $evento): void
    {
        $sugestao = Sugestao::find($evento->payload['sugestao_id']);
        if (! $sugestao) {
            return;
        }

        $this->criarIgnorandoDuplicata([
            'usuario_id' => null,
            'para_administrador' => true,
            'tipo' => 'sugestao_criada',
            'mensagem' => "Nova sugestão da {$this->nomeDaFazenda($sugestao->fazenda_id)}: {$sugestao->mensagem}",
            'sugestao_id' => $sugestao->id,
        ]);
    }

    public function processarSugestaoRespondida(EventoDominio $evento): void
    {
        $sugestao = Sugestao::find($evento->payload['sugestao_id']);
        if (! $sugestao) {
            return;
        }

        $this->criarIgnorandoDuplicata([
            'usuario_id' => $sugestao->usuario_id,
            'para_administrador' => false,
            'tipo' => 'sugestao_respondida',
            'mensagem' => "Sua sugestão foi respondida: {$sugestao->resposta}",
            'fazenda_id' => $sugestao->fazenda_id,
            'link' => "/suporte?sugestao={$sugestao->id}",
            'sugestao_id' => $sugestao->id,
        ]);
    }

    public function processarConversaSuporteAberta(EventoDominio $evento): void
    {
        $conversa = ConversaSuporte::find($evento->payload['conversa_suporte_id']);
        if (! $conversa) {
            return;
        }

        $this->criarIgnorandoDuplicata([
            'usuario_id' => null,
            'para_administrador' => true,
            'tipo' => 'conversa_suporte_aberta',
            'mensagem' => "Nova conversa de suporte da {$this->nomeDaFazenda($conversa->fazenda_id)}: {$conversa->mensagem}",
            'conversa_suporte_id' => $conversa->id,
        ]);
    }

    public function processarConversaSuporteRespondida(EventoDominio $evento): void
    {
        $conversa = ConversaSuporte::find($evento->payload['conversa_suporte_id']);
        if (! $conversa) {
            return;
        }

        $this->criarIgnorandoDuplicata([
            'usuario_id' => $conversa->usuario_id,
            'para_administrador' => false,
            'tipo' => 'conversa_suporte_respondida',
            'mensagem' => "Sua conversa de suporte foi respondida: {$conversa->resposta}",
            'fazenda_id' => $conversa->fazenda_id,
            'link' => "/suporte?conversa={$conversa->id}",
            'conversa_suporte_id' => $conversa->id,
        ]);
    }

    // DQ13-R: há um evento por fazenda do titular; a chave do aviso (a suspensão e a pessoa) deixa um só por dono.
    public function processarVerificacaoSuspensa(EventoDominio $evento): void
    {
        ['titular_id' => $titularId, 'suspensao_id' => $suspensaoId, 'motivo' => $motivo] = $evento->payload;

        app(Avisos::class)->aosDonosDoTitular($titularId, "verificacao-suspensa-{$suspensaoId}", 'verificacao_suspensa',
            'Sua verificação foi suspensa: '.MotivoDaSuspensao::texto($motivo).'.', "/titular?titular={$titularId}");
    }

    public function processarVerificacaoReativada(EventoDominio $evento): void
    {
        ['titular_id' => $titularId, 'suspensao_id' => $suspensaoId] = $evento->payload;

        app(Avisos::class)->aosDonosDoTitular($titularId, "verificacao-reativada-{$suspensaoId}", 'verificacao_reativada',
            'Sua verificação voltou a valer. Os anúncios precisam ser publicados de novo.', "/titular?titular={$titularId}");
    }

    private function criarIgnorandoDuplicata(array $dados): void
    {
        try {
            Notificacao::create($dados);
        } catch (QueryException $e) {
            if (! $this->violacaoDeUnicidade($e)) {
                throw $e;
            }
            // Reprocessamento do mesmo evento (varredura + fila disputando
            // o mesmo EventoDominio) — a Notificacao já existe, nada a fazer.
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
