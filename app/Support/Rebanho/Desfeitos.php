<?php

namespace App\Support\Rebanho;

use App\Models\Desfazer;
use App\Support\HojeDaFazenda;

/**
 * O desfazer de cada registro para os leitores (DC1 = B, DE21): `{em, por}`, o dia da fazenda e quem desfez, pelo id do registro.
 * O registro desfeito continua nas listas e na ficha, marcado `desfeita`; quem não foi desfeito não aparece no mapa (nulo).
 * Só lê.
 */
final class Desfeitos
{
    /**
     * @param  iterable<int>  $ids
     * @return array<int, array{em: string, por: ?string}>
     */
    public static function de(int $fazendaId, string $tipo, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }
        $hoje = HojeDaFazenda::de($fazendaId);

        return Desfazer::with('usuario:id,nome')->where('fazenda_id', $fazendaId)->where('tipo', $tipo)->whereIn('registro_id', $ids)->get()
            ->mapWithKeys(fn (Desfazer $d) => [(int) $d->registro_id => ['em' => $hoje->diaDe($d->created_at), 'por' => $d->usuario?->nome]])->all();
    }
}
