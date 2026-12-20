<?php

namespace App\Services\Campo;

use App\Models\EnvioCampo;
use App\Models\Usuario;

/**
 * A ligação de um fato com o envio do campo que o originou (FVL1, LVQ10): `do_campo` nas leituras da pesagem, da saúde, do nascimento e da
 * morte. Dá o "a partir do relato de" (`relato_de`, `dia`, `registrado_por`) e a linha da confirmação do desfazer ("A pesagem de José Pereira
 * volta para A validar."). Só nomes, nunca e-mail; sempre pela fazenda (INV-029). Só lê.
 */
final class LigacaoDoEnvio
{
    /**
     * @param  iterable<int>  $fatoIds
     * @return array<int, array{envio_id: int, relato_de: ?string, dia: string, registrado_por: ?string, linha_do_desfazer: string}> pela id do fato
     */
    public static function dos(int $fazendaId, string $fatoTipo, iterable $fatoIds): array
    {
        $ids = collect($fatoIds)->map(fn ($i) => (int) $i)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $envios = EnvioCampo::where('fazenda_id', $fazendaId)->where('fato_tipo', $fatoTipo)->whereIn('fato_id', $ids)
            ->whereIn('situacao', ['validado', 'lancado'])->get();
        if ($envios->isEmpty()) {
            return [];
        }
        $nomes = Usuario::whereIn('id', $envios->pluck('usuario_id')->merge($envios->pluck('resolvido_por'))->filter()->unique()->all())->pluck('nome', 'id');

        $mapa = [];
        foreach ($envios as $e) {
            $de = $nomes->get($e->usuario_id);
            $coisa = $e->tipo === 'pesagem' ? 'A pesagem' : 'A ocorrência';
            $mapa[(int) $e->fato_id] = [
                'envio_id' => (int) $e->id,
                'relato_de' => $de,
                'dia' => $e->dia->format('Y-m-d'),
                'registrado_por' => $nomes->get($e->resolvido_por),
                'linha_do_desfazer' => $coisa.' de '.($de ?? 'quem mandou').' volta para A validar.',
            ];
        }

        return $mapa;
    }
}
