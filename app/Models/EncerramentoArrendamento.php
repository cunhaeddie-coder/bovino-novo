<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** O encerramento de um contrato de arrendamento (PA10). Fato imutável (INV-026); o desfazer é o tipo `arrendamento_encerramento`. */
class EncerramentoArrendamento extends Model
{
    protected $table = 'encerramentos_arrendamento';

    protected $fillable = [
        'fazenda_id', 'arrendamento_id', 'data', 'como_terminou', 'observacao',
        'usuario_id', 'forma_pagamento_ids', 'chave_idempotencia',
    ];

    protected $casts = [
        'data' => 'date',
        'forma_pagamento_ids' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('O encerramento do arrendamento é imutável depois de registrado (INV-026).');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function arrendamento(): BelongsTo
    {
        return $this->belongsTo(Arrendamento::class);
    }

    // A linha do desfazer deste encerramento, se ele foi desfeito (no molde de `Compra::desfeita()`).
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'arrendamento_encerramento');
    }
}
