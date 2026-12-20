<?php

namespace App\Services\Campo;

use App\Models\EnvioCampo;
use App\Models\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O envio do campo como as telas o leem (E4-A7.05): quem mandou, quem resolveu, as fotos (a ordem; o arquivo sai pela rota da foto), e, na
 * pesagem validada, os pesos tirados (os do envio que não entraram na sessão da rodada). Nenhum valor em dinheiro.
 */
final class ApresentaEnvio
{
    /**
     * @param  Collection<int, EnvioCampo>  $envios
     * @return list<array<string, mixed>>
     */
    public static function lista(Collection $envios): array
    {
        if ($envios->isEmpty()) {
            return [];
        }
        $envios->load('fotos');
        $ids = $envios->pluck('usuario_id')->merge($envios->pluck('resolvido_por'))->filter()->unique()->all();
        $nomes = Usuario::whereIn('id', $ids)->pluck('nome', 'id');

        $saidas = DB::table('mortes')->where('fazenda_id', $envios->first()->fazenda_id)
            ->whereIn('id', $envios->where('fato_tipo', 'morte')->pluck('fato_id')->all())->pluck('tipo', 'id');

        return $envios->map(fn (EnvioCampo $e) => self::um($e, $nomes, $saidas))->values()->all();
    }

    /**
     * @param  Collection<int, string>|null  $nomes
     * @param  Collection<int, string>|null  $saidas  o `tipo` de cada morte (`morte` ou `sumico`), pelo id
     */
    public static function um(EnvioCampo $e, ?Collection $nomes = null, ?Collection $saidas = null): array
    {
        $e->loadMissing('fotos');
        $nomes ??= Usuario::whereIn('id', array_filter([$e->usuario_id, $e->resolvido_por]))->pluck('nome', 'id');

        return [
            'id' => (int) $e->id,
            'tipo' => $e->tipo,
            'situacao' => $e->situacao,
            'rodada' => (int) $e->rodada,
            'dia' => $e->dia->format('Y-m-d'),
            'terminado_em' => $e->terminado_em?->format('Y-m-d H:i:s'),
            'enviado_em' => $e->created_at?->toIso8601String(),
            'usuario' => ['id' => (int) $e->usuario_id, 'nome' => $nomes->get($e->usuario_id)],
            'alvo_tipo' => $e->alvo_tipo,
            'alvo_id' => $e->alvo_id === null ? null : (int) $e->alvo_id,
            'texto' => $e->texto,
            'lote_id' => $e->tipo === 'pesagem' ? ($e->conteudo['lote_id'] ?? null) : null,
            'pesagens' => $e->tipo === 'pesagem' ? ($e->conteudo['pesagens'] ?? []) : null,
            'tirados' => self::tirados($e),
            'fotos' => $e->fotos->map(fn ($f) => ['ordem' => (int) $f->ordem, 'tipo' => $f->tipo, 'bytes' => (int) $f->bytes])->values()->all(),
            'resolvido' => $e->resolvido_por === null ? null : [
                'por' => ['id' => (int) $e->resolvido_por, 'nome' => $nomes->get($e->resolvido_por)],
                'em' => $e->resolvido_em?->toIso8601String(),
            ],
            'motivo_descarte' => $e->motivo_descarte,
            'juntado_a_id' => $e->juntado_a_id === null ? null : (int) $e->juntado_a_id,
            // `saida` só na morte: `morte` ou `sumico`, como o registro da morte guardou (a tela diz "morte" ou "sumiço"); nulo nos outros fatos.
            'fato' => $e->fato_tipo === null ? null : ['tipo' => $e->fato_tipo, 'id' => (int) $e->fato_id, 'saida' => $e->fato_tipo === 'morte' ? self::saida($e, $saidas) : null],
        ];
    }

    private static function saida(EnvioCampo $e, ?Collection $saidas): ?string
    {
        return $saidas?->get((int) $e->fato_id)
            ?? DB::table('mortes')->where('fazenda_id', $e->fazenda_id)->where('id', $e->fato_id)->value('tipo');
    }

    /** @return list<int> */
    private static function tirados(EnvioCampo $e): array
    {
        if ($e->tipo !== 'pesagem' || $e->situacao !== 'validado' || $e->fato_tipo !== 'sessao_pesagem') {
            return [];
        }
        $entraram = DB::table('pesagens')->where('sessao_pesagem_id', $e->fato_id)->pluck('animal_id')->map(fn ($i) => (int) $i)->all();

        return collect($e->conteudo['pesagens'] ?? [])->pluck('animal_id')->map(fn ($i) => (int) $i)->reject(fn ($i) => in_array($i, $entraram, true))->sort()->values()->all();
    }
}
