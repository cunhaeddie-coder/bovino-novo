<?php

namespace App\Services;

use App\Models\Animal;
use App\Services\Concerns\AlteraCadastroDoAnimal;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DAc5 (P3): a marca de reprodução. Garrote (jovem): futuro rufião ou futuro
 * touro; boi adulto e touro (reprodutor): rufião; bezerro, fêmea, a sexar e
 * vendido: nada. Quem monta na marcação de cio é da MarcacaoCioService.
 */
class FuncaoReprodutivaService
{
    use AlteraCadastroDoAnimal;

    /** @return array{reenvio_detectado:bool} */
    public function marcar(int $usuarioId, int $fazendaId, int $animalId, string $funcao, string $chaveIdempotencia): array
    {
        return $this->alterar($usuarioId, $fazendaId, $animalId, $funcao, $chaveIdempotencia);
    }

    /** @return array{reenvio_detectado:bool} */
    public function tirar(int $usuarioId, int $fazendaId, int $animalId, string $chaveIdempotencia): array
    {
        return $this->alterar($usuarioId, $fazendaId, $animalId, null, $chaveIdempotencia);
    }

    private function alterar(int $usuarioId, int $fazendaId, int $animalId, ?string $funcao, string $chave): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);
        $this->garantirChave($chave);

        if ($this->historicoDaChave($fazendaId, $chave)) {
            return ['reenvio_detectado' => true];
        }
        if ($funcao !== null && ! in_array($funcao, Animal::FUNCOES_REPRODUTIVAS, true)) {
            throw new DomainException('A marca de reprodução é rufião ou touro.');
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalId, $funcao, $chave) {
                $animal = $this->animalDaFazenda($animalId, $fazendaId);
                $this->conferir($animal, $funcao);

                $antes = $animal->funcao_reprodutiva;
                if ($antes === $funcao) {
                    return ['reenvio_detectado' => false];
                }

                $animal->update(['funcao_reprodutiva' => $funcao]);
                $historico = $this->gravarTrilha($usuarioId, $animal, 'funcao_reprodutiva', $antes, $funcao, $chave, $animal->categoria);

                $tipo = $funcao === null ? 'funcao_reprodutiva_tirada' : 'funcao_reprodutiva_marcada';
                $this->registrarEvento($tipo, $fazendaId, $chave, [
                    'tipo' => $tipo, 'animal_id' => $animal->id, 'historico_id' => $historico->id,
                    'antes' => $antes, 'funcao' => $funcao,
                ], $usuarioId);

                return ['reenvio_detectado' => false];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && $this->historicoDaChave($fazendaId, $chave)) {
                return ['reenvio_detectado' => true];
            }
            throw $e;
        }
    }

    private function conferir(Animal $animal, ?string $funcao): void
    {
        if ($animal->status !== 'ativo') {
            throw new DomainException("O nº {$animal->id} não está no rebanho.");
        }
        if ($animal->sexo === Animal::SEXO_A_SEXAR) {
            throw new DomainException("Informe o sexo do nº {$animal->id} em Animais antes.");
        }
        if ($animal->sexo !== Animal::SEXO_MACHO) {
            throw new DomainException('A marca de reprodução é só de macho.');
        }
        if ($funcao === null) {
            return;
        }

        $categoria = $animal->categoria;
        if ($categoria === 'bezerro') {
            throw new DomainException('Bezerro não recebe marca de reprodução.');
        }
        if (! in_array($categoria, ['jovem', 'adulto', 'reprodutor'], true)) {
            throw new DomainException("O nº {$animal->id} está sem categoria e não recebe marca de reprodução. Informe a categoria em Animais antes.");
        }
        if ($funcao === Animal::FUNCAO_TOURO && $categoria === 'adulto') {
            throw new DomainException('No boi adulto, touro é a categoria Reprodutor; trocar a categoria fica para a etapa 4.');
        }
        if ($funcao === Animal::FUNCAO_TOURO && $categoria === 'reprodutor') {
            throw new DomainException('Já é touro pela categoria.');
        }
    }
}
