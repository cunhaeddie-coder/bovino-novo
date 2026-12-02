<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Fornecedor;
use App\Models\Usuario;
use DomainException;

/**
 * DA3 (etapa 2) — nas rotas de gravação, `fornecedor_id` precisa ser fornecedor
 * da fazenda do pedido (dono e não arquivado). Qualquer outro, existente ou
 * não, recebe a mesma resposta, sem revelar que existe (INV-029).
 */
trait ConfereFornecedorDaRota
{
    private function conferirFornecedorDaFazenda(int $usuarioId, int $fazendaId, int $fornecedorId): void
    {
        // Quem não tem relação com a fazenda recebe a recusa de sempre, não a do fornecedor.
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }

        if (! Fornecedor::daFazenda($fazendaId)->whereKey($fornecedorId)->exists()) {
            throw new DomainException('Fornecedor não encontrado nesta fazenda.');
        }
    }
}
