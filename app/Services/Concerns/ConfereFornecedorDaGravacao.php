<?php

namespace App\Services\Concerns;

use App\Models\Fornecedor;
use DomainException;

/**
 * DA3 (etapa 2) — regra do fornecedor nas gravações de Compra, Compra de
 * Insumo e Arrendamento (pelo serviço): vale o da fazenda não arquivado ou o
 * que não tem dono (do sistema, ponte do Marketplace, geral antigo); o de
 * outra fazenda e o arquivado são "não encontrado". A rota é mais estreita
 * (só o da fazenda) e confere antes, no controller.
 */
trait ConfereFornecedorDaGravacao
{
    /**
     * Com $travar, lê com sharedLock() (várias gravações ao mesmo tempo não se
     * esperam; excluir, que trava com lockForUpdate(), espera). Chamar como a
     * primeira leitura dentro da transação.
     */
    private function fornecedorDaGravacao(int $fornecedorId, int $fazendaId, bool $travar = false): Fornecedor
    {
        $consulta = Fornecedor::query();
        if ($travar) {
            $consulta->sharedLock();
        }
        $fornecedor = $consulta->find($fornecedorId);

        if (! $fornecedor
            || $fornecedor->arquivado_em !== null
            || ($fornecedor->fazenda_dona_id !== null && (int) $fornecedor->fazenda_dona_id !== $fazendaId)) {
            throw new DomainException("Fornecedor #{$fornecedorId} não encontrado.");
        }

        return $fornecedor;
    }
}
