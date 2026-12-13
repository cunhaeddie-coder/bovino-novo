<?php

namespace App\Services;

use App\Models\Animal;
use App\Models\Morte;
use App\Models\Papel;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\SaidaDoRebanho;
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

        if (! app(Acesso::class)->temPapel($usuarioId, $morte->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $morte;
    }

    public function registrar(int $usuarioId, int $fazendaId, array $animalIds, string $causa, string $dataMorte, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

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
            return DB::transaction(function () use ($usuarioId, $fazendaId, $animalIds, $causa, $dataMorte, $chaveIdempotencia) {
                // DAp15, regra 1: os animais travados só pela chave, em ordem de id; a fazenda e o `status` se
                // conferem em PHP, nas linhas travadas (que vêm atuais). Sem filtro de `status` na consulta (M1).
                $linhas = app(Travas::class)->animais(array_map('intval', $animalIds));
                $animais = Animal::hydrate(
                    $linhas->filter(fn ($a) => (int) $a->fazenda_id === $fazendaId && $a->status === 'ativo')->map(fn ($a) => (array) $a)->values()->all()
                );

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
                // INV-072, do lado da saída: o dia antes da chegada ou antes de um fato já lançado é recusado, sem efeito.
                PresencaNoRebanho::conferirSaida($animais->map(fn (Animal $a) => (object) $a->getAttributes()), $dataSaida);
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

                // FD1 (DE7): as etapas abertas dos protocolos dos animais que morreram ficam "não feitas", pela morte.
                SaidaDoRebanho::fecharProtocolos(array_map('intval', $animalIds), $dataSaida, 'morte', $morte->id);

                $this->registrarEvento('morte_registrada', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'morte_registrada', 'morte_id' => $morte->id,
                    'animal_ids' => array_values($animalIds), 'causa' => $causa,
                ], $usuarioId);

                return ['reenvio_detectado' => false, 'morte' => $morte];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'morte' => Morte::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
