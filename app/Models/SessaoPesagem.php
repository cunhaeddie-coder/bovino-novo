<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** A pesagem de um dia: o curral, a média do lote ou a chegada pela compra (DE17, LP1). Fato imutável (INV-026); o desfazer é o tipo `sessao_pesagem`. */
class SessaoPesagem extends Model
{
    public const MODOS = ['curral', 'media', 'chegada'];

    protected $table = 'sessoes_pesagem';

    protected $fillable = [
        'fazenda_id', 'lote_id', 'data', 'modo', 'peso_total', 'quantidade',
        'compra_id', 'usuario_id', 'validado_por', 'chave_idempotencia',
    ];

    protected $casts = [
        'data' => 'date',
        'peso_total' => 'decimal:2',
        'quantidade' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A sessão de pesagem é imutável depois de registrada (INV-026).');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function pesagens(): HasMany
    {
        return $this->hasMany(Pesagem::class, 'sessao_pesagem_id');
    }

    // A linha do desfazer desta sessão, se ela foi desfeita (no molde de `Compra::desfeita()`).
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'sessao_pesagem');
    }
}
