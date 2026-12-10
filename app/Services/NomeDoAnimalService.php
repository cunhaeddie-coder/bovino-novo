<?php

namespace App\Services;

use App\Models\Animal;
use App\Services\Concerns\AlteraCadastroDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DAc5 (P4): dar, trocar e apagar o nome do animal, cada um com a trilha
 * (antes, depois, quem) e o evento `nome_do_animal_alterado`. Nomes iguais na
 * mesma fazenda valem: o número do animal desfaz a dúvida.
 */
class NomeDoAnimalService
{
    use AlteraCadastroDoAnimal;

    /** @return array{reenvio_detectado:bool} */
    public function nomear(int $usuarioId, int $fazendaId, int $animalId, ?string $nome, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chaveIdempotencia);

        if ($this->historicoDaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true];
        }

        $nome = $nome === null ? null : trim($nome);
        if ($nome === '') {
            $nome = null;
        }
        if ($nome !== null && (mb_strlen($nome) < 2 || mb_strlen($nome) > 40)) {
            throw new DomainException('O nome tem de 2 a 40 letras.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalId, $nome, $chaveIdempotencia) {
                $animal = $this->animalDaFazenda($animalId, $fazendaId);
                if ($animal->status !== 'ativo') {
                    throw new DomainException("O nº {$animal->id} não está no rebanho.");
                }

                $antes = $animal->nome;
                if ($antes === $nome) {
                    return ['reenvio_detectado' => false];
                }

                $animal->update(['nome' => $nome]);
                $historico = $this->gravarTrilha($usuarioId, $animal, 'nome', $antes, $nome, $chaveIdempotencia);

                $this->registrarEvento('nome_do_animal_alterado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'nome_do_animal_alterado', 'animal_id' => $animal->id, 'historico_id' => $historico->id,
                    'antes' => $antes, 'depois' => $nome,
                ], $usuarioId);

                return ['reenvio_detectado' => false];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && $this->historicoDaChave($fazendaId, $chaveIdempotencia)) {
                return ['reenvio_detectado' => true];
            }
            throw $e;
        }
    }
}
