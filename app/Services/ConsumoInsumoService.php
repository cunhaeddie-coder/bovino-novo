<?php

namespace App\Services;

use App\Models\ConsumoInsumo;
use App\Models\Insumo;
use App\Models\Papel;
use App\Services\Concerns\RegistraEventoDominio;
use App\Support\UnidadeDoInsumo;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * O núcleo do Vertical 5 (Consumo de Insumo), nascido de
 * VERTICAL-CONSUMO-INSUMO.md, traduzindo SCHEMA-CONTRATO-CONSUMO-INSUMO.md
 * pra código real. O vertical mais enxuto até agora — sem ObrigacaoFinanceira,
 * sem FormaPagamento: o custo do Insumo já foi reconhecido na Compra,
 * Consumo é só uma baixa física de recurso (INV-004), que nunca pode deixar
 * o estoque negativo (INV-035).
 */
class ConsumoInsumoService
{
    use RegistraEventoDominio;

    public function buscar(int $usuarioId, int $consumoId): ?ConsumoInsumo
    {
        $consumo = ConsumoInsumo::find($consumoId);
        if (! $consumo) {
            return null;
        }

        if (! app(Acesso::class)->temPapel($usuarioId, $consumo->fazenda_id, Papel::QUEM_OPERA)) {
            return null;
        }

        return $consumo;
    }

    public function registrar(int $usuarioId, int $fazendaId, int $insumoId, float $quantidade, string $dataConsumo, string $chaveIdempotencia): array
    {
        app(Acesso::class)->garantirOperar($usuarioId, $fazendaId);

        if (trim($chaveIdempotencia) === '') {
            throw new DomainException('chave_idempotencia não pode ser vazia.');
        }

        // SCHEMA-CONTRATO-CONSUMO-INSUMO.md §3 — quantidade <= 0 nunca é um
        // fato real, mesma disciplina de "preço <= 0 não é Compra válida".
        if ($quantidade <= 0) {
            throw new DomainException("Consumo de Insumo exige quantidade positiva (recebido: {$quantidade}).");
        }

        try {
            return DB::transaction(function () use ($usuarioId, $fazendaId, $insumoId, $quantidade, $dataConsumo, $chaveIdempotencia) {
                $insumo = Insumo::where('id', $insumoId)
                    ->where('fazenda_id', $fazendaId)
                    ->lockForUpdate()
                    ->first();

                if (! $insumo) {
                    throw new DomainException("Insumo #{$insumoId} não encontrado ou não pertence a esta Fazenda.");
                }

                // INV-028 — o reenvio é conferido DEPOIS da trava do Insumo (no
                // molde de VendaService): quem esperou a trava e chega com a
                // chave de um consumo que acabou de gravar recebe o reenvio, não
                // o "Só há N no estoque". Escopo da Fazenda: nunca devolve o
                // registro de outra operação (INV-037, INV-067).
                if ($existente = ConsumoInsumo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->lockForUpdate()->first()) {
                    return ['reenvio_detectado' => true, 'consumo' => $existente];
                }

                // INV-035 — recheck dentro da transação, sob lockForUpdate:
                // consumo nunca deixa o estoque negativo.
                if ((float) $insumo->quantidade < $quantidade) {
                    // DAc3: a quantidade com a unidade ("Só há 17 doses de X no estoque.").
                    throw new DomainException(
                        'Só há '.UnidadeDoInsumo::quantidadeDe($insumo->quantidade, $insumo->unidade, $insumo->nome).' no estoque.'
                    );
                }

                $insumo->update(['quantidade' => $insumo->quantidade - $quantidade]);

                $consumo = ConsumoInsumo::create([
                    'fazenda_id' => $fazendaId,
                    'insumo_id' => $insumoId,
                    'quantidade' => $quantidade,
                    'data_consumo' => $dataConsumo,
                    'chave_idempotencia' => $chaveIdempotencia,
                ]);

                $this->registrarEvento('consumo_insumo_registrado', $fazendaId, $chaveIdempotencia, [
                    'tipo' => 'consumo_insumo_registrado', 'insumo_id' => $insumoId,
                    'quantidade' => $quantidade, 'fazenda_id' => $fazendaId,
                ], $usuarioId);

                return [
                    'reenvio_detectado' => false,
                    'consumo' => $consumo,
                    'insumo' => $insumo->fresh(),
                ];
            });
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                return ['reenvio_detectado' => true, 'consumo' => ConsumoInsumo::where('fazenda_id', $fazendaId)->where('chave_idempotencia', $chaveIdempotencia)->firstOrFail()];
            }
            throw $e;
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
