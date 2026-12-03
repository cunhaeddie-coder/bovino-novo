<?php

namespace App\Services\Concerns;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\Usuario;
use DomainException;

/**
 * O que o nome do animal e a marca de reprodução (DAc5) têm em comum: a
 * relação com a fazenda, a chave de idempotência, o animal travado da
 * fazenda e a linha de trilha (antes, depois, quem).
 */
trait AlteraCadastroDoAnimal
{
    use RegistraEventoDominio;

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    private function garantirChave(string $chave): void
    {
        if (trim($chave) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    // Animal de outra fazenda e animal que não existe dão a mesma resposta.
    private function animalDaFazenda(int $animalId, int $fazendaId): Animal
    {
        $animal = Animal::where('fazenda_id', $fazendaId)->where('id', $animalId)->lockForUpdate()->first();
        if ($animal === null) {
            throw new DomainException('Animal não encontrado nesta fazenda.');
        }

        return $animal;
    }

    private function gravarTrilha(int $usuarioId, Animal $animal, string $campo, mixed $antes, mixed $depois, string $chave): AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::create([
            'fazenda_id' => $animal->fazenda_id,
            'usuario_id' => $usuarioId,
            'alteracoes' => [['animal_id' => $animal->id, 'antes' => [$campo => $antes], 'depois' => [$campo => $depois]]],
            'chave_idempotencia' => $chave,
        ]);
    }
}
