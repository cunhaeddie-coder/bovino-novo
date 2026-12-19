<?php

namespace App\Support\Rebanho;

use App\Support\RotuloDoAnimal;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A conferência do animal reservado para venda (DE18, LSV6, SV2 = A), num lugar só: o animal numa separação `aberta` ou numa GTA
 * `emitida` não entra em outra separação, em outra GTA nem em venda, pagamento com animal, troca, transferência ou anúncio. Só lê;
 * roda sob a trava dos animais (quem chama já os travou, em ordem de id). A frase é a do desenho 14 e a da FGT1:
 * "A novilha nº 120 está separada para venda desde 28/11/2026." e "O boi nº 103 está na GTA de 01/12/2026 para Frigorífico Pantanal."
 * Com mais de um animal reservado, a frase é a do de menor número.
 *
 * `$exceto` diz a separação ou a GTA que está concluindo (ou virando GTA): os animais dela passam.
 */
final class ReservaDeVenda
{
    /**
     * @param  iterable<object>  $linhas  as linhas travadas dos animais
     * @param  array{separacao_venda?: int, gta?: int}  $exceto
     */
    public static function conferir(iterable $linhas, array $exceto = []): void
    {
        $animais = collect($linhas)->sortBy('id')->values();
        $reserva = self::dosAnimais($animais->pluck('id')->map(fn ($id) => (int) $id)->all(), $exceto);

        foreach ($animais as $animal) {
            $achada = $reserva[(int) $animal->id] ?? null;
            if ($achada === null) {
                continue;
            }
            $rotulo = RotuloDoAnimal::de($animal->sexo ?? null, $animal->categoria ?? null, (int) $animal->id, true);
            $dia = Carbon::createFromFormat('!Y-m-d', $achada['desde'])->format('d/m/Y');
            if ($achada['tipo'] === 'separacao') {
                $a = str_starts_with($rotulo, 'A ') ? 'a' : 'o';

                throw new DomainException("{$rotulo} está separad{$a} para venda desde {$dia}.");
            }

            throw new DomainException("{$rotulo} está na GTA de {$dia} para {$achada['destino']}.");
        }
    }

    /**
     * A reserva de cada animal: `tipo` (`separacao` ou `gta`), `id`, `desde` (o dia, AAAA-MM-DD) e `destino` (o da GTA, ou o comprador
     * da separação). Uma consulta para a lista inteira (LSV11: a marca nas listas).
     *
     * @param  list<int>  $ids
     * @param  array{separacao_venda?: int, gta?: int}  $exceto
     * @return array<int, array{tipo: string, id: int, desde: string, destino: ?string}>
     */
    public static function dosAnimais(array $ids, array $exceto = []): array
    {
        if ($ids === []) {
            return [];
        }
        $fazendas = DB::table('animais')->whereIn('id', $ids)->distinct()->pluck('fazenda_id')->map(fn ($f) => (int) $f)->all();
        $achadas = [];

        $separacoes = DB::table('separacoes_venda')->whereIn('fazenda_id', $fazendas)->where('status', 'aberta')
            ->orderBy('data_separacao')->orderBy('id')->get(['id', 'animal_ids', 'data_separacao', 'comprador']);
        foreach ($separacoes as $s) {
            if (($exceto['separacao_venda'] ?? null) === (int) $s->id) {
                continue;
            }
            foreach (array_intersect(array_map('intval', json_decode((string) $s->animal_ids, true) ?: []), $ids) as $animalId) {
                $achadas[$animalId] ??= ['tipo' => 'separacao', 'id' => (int) $s->id, 'desde' => substr((string) $s->data_separacao, 0, 10), 'destino' => $s->comprador];
            }
        }

        $gtas = DB::table('gtas')->whereIn('fazenda_id', $fazendas)->where('status', 'emitida')
            ->orderBy('data_emissao')->orderBy('id')->get(['id', 'animal_ids', 'data_emissao', 'destino']);
        foreach ($gtas as $g) {
            if (($exceto['gta'] ?? null) === (int) $g->id) {
                continue;
            }
            foreach (array_intersect(array_map('intval', json_decode((string) $g->animal_ids, true) ?: []), $ids) as $animalId) {
                $achadas[$animalId] ??= ['tipo' => 'gta', 'id' => (int) $g->id, 'desde' => substr((string) $g->data_emissao, 0, 10), 'destino' => $g->destino];
            }
        }

        return $achadas;
    }
}
