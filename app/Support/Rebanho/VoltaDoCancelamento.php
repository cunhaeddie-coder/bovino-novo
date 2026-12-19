<?php

namespace App\Support\Rebanho;

use App\Exceptions\RecusaPorFato;
use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * A conferência do desfazer do cancelamento da GTA e da separação (SV4 = A, E4-A5.10): sob a trava dos animais, cada um tem de estar
 * ativo na fazenda e livre. Recusa, sem efeito, com o fato e a frase da FSV1, pelo animal de menor número:
 * "Não dá para desfazer: a novilha nº 120 entrou na GTA de 10/12/2026. Cancele a GTA antes." (e o mesmo com "foi vendida em …",
 * "está separada para venda desde …" e "saiu do rebanho em …"). Só lê.
 */
final class VoltaDoCancelamento
{
    /** @param iterable<object> $linhas as linhas travadas dos animais, de qualquer ordem */
    public static function conferir(iterable $linhas, int $fazendaId): void
    {
        $animais = collect($linhas)->sortBy('id')->values();
        $reserva = ReservaDeVenda::dosAnimais($animais->pluck('id')->map(fn ($id) => (int) $id)->all());

        foreach ($animais as $animal) {
            $id = (int) $animal->id;
            $r = RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, $id);
            $o = str_starts_with($r, 'a ') ? 'a' : 'o';

            if ((int) $animal->fazenda_id === $fazendaId && $animal->status === 'ativo') {
                $achada = $reserva[$id] ?? null;
                if ($achada === null) {
                    continue;
                }
                $dia = $achada['desde'];
                if ($achada['tipo'] === 'gta') {
                    throw new RecusaPorFato("Não dá para desfazer: {$r} entrou na GTA de ".self::br($dia).'. Cancele a GTA antes.', ['tipo' => 'gta', 'id' => $achada['id'], 'animal_id' => $id, 'data' => $dia]);
                }

                throw new RecusaPorFato("Não dá para desfazer: {$r} está separad{$o} para venda desde ".self::br($dia).'. Cancele a separação antes.', ['tipo' => 'separacao_venda', 'id' => $achada['id'], 'animal_id' => $id, 'data' => $dia]);
            }

            $dia = $animal->data_saida === null ? null : substr((string) $animal->data_saida, 0, 10);
            if ($dia !== null) {
                $fato = FatoQueSegura::primeiro([$id], $dia, [], ['venda', 'gta', 'morte', 'sumico', 'transferencia', 'troca', 'forma_pagamento']);
                if ($fato !== null && (int) ($fato['animal_id'] ?? 0) === $id) {
                    throw new RecusaPorFato(FraseDoFato::de($fato), $fato);
                }
            }

            throw new DomainException("Não dá para desfazer: {$r} saiu do rebanho".($dia === null ? '' : ' em '.self::br($dia)).'.');
        }
    }

    private static function br(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', $dia)->format('d/m/Y');
    }
}
