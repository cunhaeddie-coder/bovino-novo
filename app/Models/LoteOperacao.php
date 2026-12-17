<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Dividir ou juntar lotes (DE17, LP13). Fato imutável (INV-026); o desfazer é o tipo `lote_operacao`. */
class LoteOperacao extends Model
{
    public const TIPOS = ['dividir', 'juntar'];

    protected $table = 'lote_operacoes';

    protected $fillable = ['fazenda_id', 'tipo', 'lote_origem_id', 'lote_destino_id', 'animal_ids', 'usuario_id', 'chave_idempotencia'];

    protected $casts = [
        'animal_ids' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A operação de lote é imutável depois de registrada (INV-026).');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function loteOrigem(): BelongsTo
    {
        return $this->belongsTo(Lote::class, 'lote_origem_id');
    }

    public function loteDestino(): BelongsTo
    {
        return $this->belongsTo(Lote::class, 'lote_destino_id');
    }

    // A linha do desfazer desta operação, se ela foi desfeita (no molde de `Compra::desfeita()`).
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'lote_operacao');
    }
}
