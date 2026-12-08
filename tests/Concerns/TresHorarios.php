<?php

namespace Tests\Concerns;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;

/**
 * Três fazendas no mesmo teste, cada uma com um dono (DAr13): Goiás (Brasília), Mato Grosso do
 * Sul (1 hora a menos) e Acre (2 horas a menos). Com `mesmoTitular: true` as três são do
 * mesmo titular, para a transferência. Os relógios da DAr13 (UTC, 08/12/2026) dão o dia de cada
 * uma: `02:30` 07/12 nas três; `03:30` 08/12, 07/12, 07/12; `04:30` 08/12, 08/12, 07/12;
 * `15:00` 08/12 nas três.
 */
trait TresHorarios
{
    /** @return array<string, array{string, string, string, string}> o relógio UTC e o dia esperado de cada fazenda (goias, ms, acre) */
    public static function osQuatroRelogios(): array
    {
        return [
            '02:30' => ['2026-12-08 02:30:00', '2026-12-07', '2026-12-07', '2026-12-07'],
            '03:30' => ['2026-12-08 03:30:00', '2026-12-08', '2026-12-07', '2026-12-07'],
            '04:30' => ['2026-12-08 04:30:00', '2026-12-08', '2026-12-08', '2026-12-07'],
            '15:00' => ['2026-12-08 15:00:00', '2026-12-08', '2026-12-08', '2026-12-08'],
        ];
    }

    /** @return array{goias: Fazenda, ms: Fazenda, acre: Fazenda, donos: array{goias: Usuario, ms: Usuario, acre: Usuario}} */
    protected function tresFazendas(bool $mesmoTitular = false): array
    {
        $titular = $mesmoTitular ? Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']) : null;
        $resultado = ['donos' => []];

        foreach (['goias' => ['Fazenda Goiás', 'GO'], 'ms' => ['Fazenda Sul', 'MS'], 'acre' => ['Fazenda Acre', 'AC']] as $chave => [$nome, $estado]) {
            $fazenda = Fazenda::create([
                'nome' => $nome,
                'estado' => $estado,
                'titular_id' => $titular?->id,
            ]);
            $dono = Usuario::create(['nome' => "Dono {$nome}", 'email' => "dono-{$chave}@exemplo.test"]);
            Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
            $resultado[$chave] = $fazenda;
            $resultado['donos'][$chave] = $dono;
        }

        return $resultado;
    }
}
