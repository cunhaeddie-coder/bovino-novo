<?php

namespace App\Services\Concerns;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\EventoDominio;
use App\Models\Fazenda;

/**
 * O evento de domínio gravado na mesma transação do fato (INV-027, outbox +
 * varredura): o processador de eventos lê os pendentes e aplica as
 * consequências desacopladas (notificação, carteira, auditoria).
 *
 * Era um método privado copiado em 25 Services (achado registrado no mapa
 * desde 15/09/2026; roteiro até a publicação, etapa 1, 27/10/2026). Um lugar
 * só: mudar o formato do evento muda pra todos.
 */
trait RegistraEventoDominio
{
    // A chave do evento é a do fato + ":evento" — única por (fazenda_id,
    // chave_idempotencia), então o mesmo fato nunca gera dois eventos.
    //
    // DA13: `$usuarioId` é a pessoa que registrou e é obrigatório (T42). `null` só para evento de sistema
    // (consequência do outbox, comando da agência).
    //
    // DA13: antes de gravar, confere com `sharedLock()` que a fazenda não foi apagada. O apagar trava a fazenda com
    // `lockForUpdate()` como primeira consulta; quem já tinha a trava compartilhada termina antes, quem chega depois vê a
    // fazenda apagada e é recusado, e a transação inteira volta. Só vale dentro de uma transação, e depois do primeiro
    // evento da transação nenhuma trava nova (ver `Travas`).
    private function registrarEvento(string $tipo, int $fazendaId, string $chaveIdempotenciaDoFato, array $payload, ?int $usuarioId): EventoDominio
    {
        $viva = Fazenda::whereKey($fazendaId)->whereNull('apagada_em')->sharedLock()->exists();
        if (! $viva) {
            throw new FazendaNaoEncontrada;
        }

        return EventoDominio::create([
            'tipo' => $tipo,
            'fazenda_id' => $fazendaId,
            'chave_idempotencia' => $chaveIdempotenciaDoFato.':evento',
            'payload' => $payload,
            'status_consequencia' => 'pendente',
            'usuario_id' => $usuarioId,
        ]);
    }
}
