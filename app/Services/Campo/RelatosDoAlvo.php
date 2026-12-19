<?php

namespace App\Services\Campo;

use App\Models\EnvioCampo;
use App\Models\Usuario;
use App\Support\HojeDaFazenda;

/**
 * Os relatos guardados (VC6 = A): a ocorrência do campo que quem opera guardou como relato aparece no histórico do alvo dela (o animal, o
 * lote ou o piquete). Cada linha: `{tipo: 'relato', data, em, texto, relato_de, guardado_por, envio_id, fotos}`. Só lê.
 */
final class RelatosDoAlvo
{
    /** @return list<array<string, mixed>> */
    public static function de(int $fazendaId, string $alvoTipo, int $alvoId): array
    {
        $envios = EnvioCampo::with('fotos')->where('fazenda_id', $fazendaId)->where('situacao', 'relato')
            ->where('alvo_tipo', $alvoTipo)->where('alvo_id', $alvoId)->orderBy('id')->get();
        if ($envios->isEmpty()) {
            return [];
        }
        $nomes = Usuario::whereIn('id', $envios->pluck('usuario_id')->merge($envios->pluck('resolvido_por'))->filter()->unique()->all())->pluck('nome', 'id');
        $hoje = HojeDaFazenda::de($fazendaId);

        return $envios->map(fn (EnvioCampo $e) => [
            'tipo' => 'relato',
            'data' => $e->dia->format('Y-m-d'),
            'em' => $e->resolvido_em?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'texto' => $e->texto,
            'relato_de' => $nomes->get($e->usuario_id),
            'guardado_por' => $nomes->get($e->resolvido_por),
            'guardado_em' => $e->resolvido_em === null ? null : $hoje->diaDe($e->resolvido_em),
            'envio_id' => (int) $e->id,
            'fotos' => $e->fotos->map(fn ($f) => (int) $f->ordem)->values()->all(),
        ])->all();
    }
}
