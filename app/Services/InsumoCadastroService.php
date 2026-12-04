<?php

namespace App\Services;

use App\Models\Insumo;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * DAc3 (acertos da etapa 2): informar a unidade de um insumo antigo, uma vez
 * só. Corrigir uma unidade já informada fica para a etapa 4.
 */
class InsumoCadastroService
{
    use RegistraEventoDominio;

    /** @return array{insumo: Insumo, efeito: bool} efeito é falso quando a mesma unidade já estava gravada */
    public function informarUnidade(int $usuarioId, int $fazendaId, int $insumoId, string $unidade): array
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }

        if (! UnidadeDoInsumo::valida($unidade)) {
            throw new DomainException('Unidade inválida: use '.UnidadeDoInsumo::listaParaMensagem().'.');
        }

        return DB::transaction(function () use ($fazendaId, $insumoId, $unidade) {
            $insumo = Insumo::where('id', $insumoId)->where('fazenda_id', $fazendaId)->lockForUpdate()->first();
            if (! $insumo) {
                throw new DomainException('Insumo não encontrado.');
            }

            if ($insumo->unidade === $unidade) {
                return ['insumo' => $insumo, 'efeito' => false];
            }
            if ($insumo->unidade !== null) {
                throw new DomainException("A unidade do insumo {$insumo->nome} já é ".UnidadeDoInsumo::nome($insumo->unidade, false).'; corrigir fica para a etapa 4.');
            }

            $insumo->update(['unidade' => $unidade]);

            $this->registrarEvento('insumo_unidade_informada', $fazendaId, "insumo:{$insumo->id}:unidade", [
                'tipo' => 'insumo_unidade_informada', 'insumo_id' => $insumo->id,
                'unidade' => $unidade, 'fazenda_id' => $fazendaId,
            ]);

            return ['insumo' => $insumo, 'efeito' => true];
        });
    }
}
