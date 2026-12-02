<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Morte;
use App\Models\Usuario;
use App\Services\Concerns\RegistraEventoDominio;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 7 (Rebanho — Morte), nascido de VERTICAL-MORTE.md,
 * traduzindo SCHEMA-CONTRATO-MORTE.md pra código real. Diferente de
 * Marketplace/GTA, NUNCA chama VendaService — isso fabricaria um resultado
 * financeiro (CPV, receita, ObrigacaoFinanceira) que a Morte, por decisão
 * direta do produtor, nunca tem. Desde a E4 (DA10) a morte não toca o lote
 * nem o custo de ninguém: cada animal tem o custo dele, e o lote só conta os
 * animais ativos, lidos dos animais (INV-001, "venda, morte, perda").
 */
class MorteService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $morteId): ?Morte
    {
        $morte = Morte::find($morteId);
        if (! $morte) {
            return null;
        }

        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($morte->fazenda_id)) {
            return null;
        }

        return $morte;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $causa, string $dataMorte, string $chaveIdempotencia): array
    {
        $this->garantirRelacaoComFazenda($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        if ($existente = Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->first()) {
            return ['reenvio_detectado' => true, 'morte' => $existente];
        }

        if (empty($animalIds)) {
            throw new DomainException('Uma Morte precisa de pelo menos um animal.');
        }

        // INV-038 — causa sempre obrigatória, "desconhecida" é valor válido,
        // string vazia nunca é.
        if (trim($causa) === '') {
            throw new DomainException('Morte exige causa registrada — "desconhecida" é um valor válido, vazio não.');
        }

        try {
            return DB::transaction(function () use ($fazendaId, $animalIds, $causa, $dataMorte, $chaveIdempotencia) {
                $animais = Animal::where('fazenda_id', $fazendaId)
                    ->whereIn('id', $animalIds)
                    ->where('status', 'ativo')
                    ->lockForUpdate()
                    ->get();

                if ($animais->count() !== count($animalIds)) {
                    // Mesmo padrão de VendaService::registrar() — pode ser
                    // reenvio que perdeu a corrida pelo lock, não pedido
                    // inválido.
                    $concorrente = Morte::where('fazenda_id', $fazendaId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();
                    if ($concorrente) {
                        return ['reenvio_detectado' => true, 'morte' => $concorrente];
                    }

                    throw new DomainException(
                        'Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.'
                    );
                }

                $dataSaida = Carbon::parse($dataMorte)->toDateString();
                $animais->each(fn (Animal $a) => $a->update(['status' => 'morto', 'data_saida' => $dataSaida]));

                // E4 (DA10) — a morte não toca o lote nem o custo de ninguém: o lote só
                // conta os animais ativos, lidos dos animais, e o animal que morreu
                // continua apontando para o lote dele.

                $morte = Morte::create([
                    'fazenda_id' => $fazendaId,
                    'animal_ids' => array_values($animalIds),
                    'causa' => $causa,
                    'data_morte' => $dataMorte,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('morte_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'morte_registrada', 'morte_id' => $morte->id,
                    'animal_ids' => array_values($animalIds), 'causa' => $causa,
                ]);

                return ['reenvio_detectado' => false, 'morte' => $morte];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'morte' => Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function garantirRelacaoComFazenda(int $usuarioId, int $fazendaId): void
    {
        $usuario = Usuario::findOrFail($usuarioId);
        if (! $usuario->temRelacaoComFazenda($fazendaId)) {
            throw new DomainException("Operação recusada: usuário {$usuarioId} sem relação com a Fazenda {$fazendaId}.");
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
