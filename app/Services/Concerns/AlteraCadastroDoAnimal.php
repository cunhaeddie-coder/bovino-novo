<?php

namespace App\Services\Concerns;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use DomainException;

/**
 * O que o nome do animal e a marca de reprodução (DAc5) têm em comum: a
 * relação com a fazenda, a chave de idempotência, o animal travado da
 * fazenda e a linha de trilha (antes, depois, quem).
 */
trait AlteraCadastroDoAnimal
{
    use RegistraEventoDominio;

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
            throw new DomainException('Animal não encontrado.');
        }

        return $animal;
    }

    private function gravarTrilha(int $usuarioId, Animal $animal, string $campo, mixed $antes, mixed $depois, string $chave, ?string $categoriaDoDia = null): AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::create([
            'fazenda_id' => $animal->fazenda_id,
            'usuario_id' => $usuarioId,
            'alteracoes' => [array_filter([
                'animal_id' => $animal->id, 'antes' => [$campo => $antes], 'depois' => [$campo => $depois],
                // A categoria que o animal tinha no dia do fato: o histórico lê a marca por ela (a de hoje pode ser outra).
                'categoria_do_dia' => $categoriaDoDia,
            ], fn ($v) => $v !== null)],
            'chave_idempotencia' => $chave,
        ]);
    }

    /**
     * A trilha da correção do cadastro (E4-A2.09, LC2.27): uma linha com todos os campos que mudaram, cada um com o valor de antes
     * e o de depois, a `acao` `corrigir` e o motivo (opcional).
     *
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $depois
     */
    private function gravarCorrecao(int $usuarioId, Animal $animal, array $antes, array $depois, ?string $motivo, string $chave): AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::create([
            'fazenda_id' => $animal->fazenda_id,
            'usuario_id' => $usuarioId,
            'alteracoes' => [['animal_id' => $animal->id, 'acao' => 'corrigir', 'antes' => $antes, 'depois' => $depois, 'motivo' => $motivo]],
            'chave_idempotencia' => $chave,
        ]);
    }
}
