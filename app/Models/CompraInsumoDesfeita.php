<?php

namespace App\Models;

use App\Models\Builders\CompraInsumoDesfeitaBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CompraInsumoDesfeita extends Model
{
    protected $table = 'compras_insumo_desfeitas';

    protected $fillable = ['fazenda_id', 'compra_insumo_id', 'usuario_id', 'chave_idempotencia'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Compra de Insumo desfeita é um fato: não se altera depois de criada.');
        });
        static::deleting(function () {
            throw new LogicException('Compra de Insumo desfeita é um fato: não se apaga.');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function compraInsumo(): BelongsTo
    {
        return $this->belongsTo(CompraInsumo::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function newEloquentBuilder($query): Builder
    {
        return new CompraInsumoDesfeitaBuilder($query);
    }
}
