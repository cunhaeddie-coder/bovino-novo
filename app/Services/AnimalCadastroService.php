<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\GruposDeAnimais;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * DA7 — "completar dados" do animal (INV-018): preenche o sexo, a categoria
 * e a raça que faltam, de vários animais numa ação só. Nunca muda um valor já
 * informado (corrigir cadastro fica para a etapa 4): qualquer pedido assim
 * recusa a ação inteira.
 */
class AnimalCadastroService
{
    use RegistraEventoDominio;

    /**
     * @param  array<int,array<string,mixed>>  $alteracoes  [{animal_id, sexo?, categoria?, raca?}]
     * @return array{reenvio_detectado:bool,historico:AnimalCadastroHistorico}
     */
    public function completar(int $usuarioId, int $fazendaId, array $alteracoes, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = $this->historicoDaChave($fazendaId, $chaveIdempotencia)) {
            return ['reenvio_detectado' => true, 'historico' => $existente];
        }

        $pedidos = $this->validarPedidos($alteracoes);

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $pedidos, $chaveIdempotencia) {
                // Trava em ordem de id (sem impasse entre duas telas) e confere
                // SOB a trava: a segunda tela encontra o estado já preenchido
                // pela primeira e é recusada inteira.
                $ids = array_keys($pedidos);
                sort($ids);
                $animais = Animal::where('fazenda_id', $fazendaId)->whereIn('id', $ids)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $trilha = [];
                foreach ($ids as $id) {
                    $animal = $animais->get($id);
                    if ($animal === null) {
                        throw new DomainException("Animal #{$id} não encontrado.");
                    }
                    if ($animal->status !== 'ativo') {
                        throw new DomainException("O #{$id} não está ativo; só animal ativo é completado.");
                    }

                    $pedido = $pedidos[$id];
                    $antes = [
                        'sexo' => $animal->sexo,
                        'categoria' => $animal->categoria,
                        'raca' => $animal->raca,
                    ];
                    $depois = $antes;

                    if ($pedido['sexo'] !== null) {
                        if ($antes['sexo'] !== Animal::SEXO_A_SEXAR) {
                            throw new DomainException("O #{$id} já tem sexo; corrigir fica para a etapa 4.");
                        }
                        $depois['sexo'] = $pedido['sexo'];
                    }
                    if ($pedido['categoria'] !== null) {
                        if ($antes['categoria'] !== null && trim((string) $antes['categoria']) !== '') {
                            throw new DomainException("O #{$id} já tem categoria; corrigir fica para a etapa 4.");
                        }
                        $depois['categoria'] = $pedido['categoria'];
                    }
                    if ($pedido['raca'] !== null) {
                        if ($antes['raca'] !== null && trim((string) $antes['raca']) !== '') {
                            throw new DomainException("O #{$id} já tem raça; corrigir fica para a etapa 4.");
                        }
                        $depois['raca'] = $pedido['raca'];
                    }
                    if ($depois['categoria'] === 'reprodutor' && $depois['sexo'] !== Animal::SEXO_MACHO) {
                        throw new DomainException("O #{$id}: reprodutor é só macho.");
                    }

                    $animal->update($depois);
                    $trilha[] = ['animal_id' => $id, 'antes' => $antes, 'depois' => $depois];
                }

                $historico = AnimalCadastroHistorico::create([
                    'fazenda_id' => $fazendaId,
                    'usuario_id' => $usuarioId,
                    'alteracoes' => $trilha,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('cadastro_do_animal_completado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'cadastro_do_animal_completado', 'historico_id' => $historico->id,
                    'fazenda_id' => $fazendaId, 'quantidade' => count($trilha),
                ]);

                return ['reenvio_detectado' => false, 'historico' => $historico];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' && ($existente = $this->historicoDaChave($fazendaId, $chaveIdempotencia))) {
                return ['reenvio_detectado' => true, 'historico' => $existente];
            }
            throw $e;
        }
    }

    /**
     * Formato e limites, sem tocar no banco.
     *
     * @return array<int,array{sexo:?string,categoria:?string,raca:?string}> por animal_id
     */
    private function validarPedidos(array $alteracoes): array
    {
        if ($alteracoes === []) {
            throw new DomainException('Informe ao menos um animal para completar.');
        }
        if (count($alteracoes) > GruposDeAnimais::LIMITE_ANIMAIS) {
            throw new DomainException('No máximo 1.000 alterações por ação; envie o resto separado.');
        }

        $pedidos = [];
        foreach (array_values($alteracoes) as $i => $item) {
            $n = $i + 1;
            $id = is_array($item) ? ($item['animal_id'] ?? null) : null;
            if (is_string($id) && preg_match('/^[0-9]+$/', $id)) {
                $id = (int) $id;
            }
            if (! is_int($id) || $id < 1) {
                throw new DomainException("Alteração {$n}: informe animal_id.");
            }
            if (isset($pedidos[$id])) {
                throw new DomainException("O #{$id} aparece mais de uma vez; envie uma alteração por animal.");
            }

            $sexo = $item['sexo'] ?? null;
            if ($sexo !== null && (! is_string($sexo) || ! in_array($sexo, [Animal::SEXO_MACHO, Animal::SEXO_FEMEA], true))) {
                throw new DomainException("O #{$id}: sexo deve ser macho ou femea.");
            }
            $categoria = $item['categoria'] ?? null;
            if ($categoria !== null && (! is_string($categoria) || ! in_array($categoria, GruposDeAnimais::CATEGORIAS, true))) {
                throw new DomainException("O #{$id}: categoria deve ser bezerro, jovem, adulto ou reprodutor.");
            }
            $raca = GruposDeAnimais::raca($item['raca'] ?? null, "O #{$id}: raça");
            if ($sexo === null && $categoria === null && $raca === null) {
                throw new DomainException("O #{$id}: informe sexo, categoria ou raça a completar.");
            }

            $pedidos[$id] = ['sexo' => $sexo, 'categoria' => $categoria, 'raca' => $raca];
        }

        return $pedidos;
    }

    private function historicoDaChave(int $fazendaId, string $chave): ?AnimalCadastroHistorico
    {
        return AnimalCadastroHistorico::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chave)->first();
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }
}
