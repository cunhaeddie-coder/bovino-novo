<?php

namespace App\Models;

use App\Models\Builders\FatoImutavelBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PiqueteHistorico extends Model
{
    protected $table = 'piquete_historico';

    public const UPDATED_AT = null;

    protected $fillable = ['fazenda_id', 'piquete_id', 'usuario_id', 'tipo', 'alteracoes', 'chave_idempotencia'];

    protected $casts = ['alteracoes' => 'array'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Histórico do piquete é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('Histórico do piquete é um fato: não se apaga.');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function piquete(): BelongsTo
    {
        return $this->belongsTo(Piquete::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function newEloquentBuilder($query): Builder
    {
        return new FatoImutavelBuilder($query);
    }
}
