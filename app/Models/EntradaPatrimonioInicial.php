<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EntradaPatrimonioInicial extends Model
{
    protected $table = 'entradas_patrimonio_inicial';

    protected $fillable = [
        'fazenda_id', 'usuario_id', 'data_referencia', 'quantidade',
        'valor_total_declarado', 'chave_idempotencia',
    ];

    protected $casts = [
        'data_referencia' => 'date',
        'quantidade' => 'integer',
        'valor_total_declarado' => 'decimal:2',
    ];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function itens(): HasMany
    {
        return $this->hasMany(EntradaPatrimonioInicialAnimal::class, 'entrada_id');
    }
}
