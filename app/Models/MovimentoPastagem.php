<?php

namespace App\Models;

use App\Models\Builders\MovimentoPastagemBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class MovimentoPastagem extends Model
{
    protected $table = 'movimentos_pastagem';

    protected $fillable = ['fazenda_id', 'usuario_id', 'data', 'lote_id', 'troca_piquete_id', 'carga', 'desfeito_em', 'desfeito_por', 'chave_idempotencia'];

    // DAp3: o movimento é um fato. Só muda para marcar o desfeito
    // (desfeito_em e desfeito_por juntos), uma vez, sem mexer em outro campo.
    protected static function booted(): void
    {
        static::updating(function (self $movimento) {
            $mudou = array_diff(array_keys($movimento->getDirty()), ['updated_at']);
            if (array_diff($mudou, ['desfeito_em', 'desfeito_por']) !== []) {
                throw new LogicException('Movimento de pastagem só muda para marcar o desfeito.');
            }
            if ($movimento->getOriginal('desfeito_em') !== null || $movimento->getOriginal('desfeito_por') !== null) {
                throw new LogicException('Movimento de pastagem já foi desfeito: não se desfaz de novo nem se reabre.');
            }
            if ($movimento->getAttribute('desfeito_em') === null || $movimento->getAttribute('desfeito_por') === null) {
                throw new LogicException('O desfeito grava desfeito_em e desfeito_por juntos.');
            }
        });
        static::deleting(function () {
            throw new LogicException('Movimento de pastagem é um fato: não se apaga.');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function troca(): BelongsTo
    {
        return $this->belongsTo(TrocaPiquete::class, 'troca_piquete_id');
    }

    public function destinos(): HasMany
    {
        return $this->hasMany(MovimentoPastagemDestino::class, 'movimento_id');
    }

    public function animais(): HasMany
    {
        return $this->hasMany(MovimentoPastagemAnimal::class, 'movimento_id');
    }

    public function newEloquentBuilder($query): Builder
    {
        return new MovimentoPastagemBuilder($query);
    }
}
