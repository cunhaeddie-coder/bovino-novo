<?php

namespace App\Models;

use App\Models\Builders\CompraBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Compra extends Model
{
    protected $fillable = [
        'fazenda_id', 'fornecedor_id', 'compra_original_id', 'chave_idempotencia',
        'data_compra', 'valor_total', 'deducao_fiscal', 'fiscal_e_premissa', 'imposto_pago',
    ];

    protected $casts = [
        'data_compra' => 'datetime',
        'valor_total' => 'decimal:2',
        'deducao_fiscal' => 'decimal:2',
        'imposto_pago' => 'decimal:2',
        'fiscal_e_premissa' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Mesmo padrão de Venda::booted() — imutabilidade depois de criada.
        static::updating(function () {
            throw new LogicException(
                'Compra é imutável depois de criada (mesmo padrão de INV-026) — correção deve criar uma nova linha, nunca alterar esta.'
            );
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(Compra::class, 'compra_original_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(CompraItem::class);
    }

    public function obrigacaoFinanceira(): HasOne
    {
        // A conta da própria compra; a do imposto (DQ11) fica à parte, marcada `imposto`.
        return $this->hasOne(ObrigacaoFinanceira::class)->where('imposto', false);
    }

    // E4-A1.12 (DE11): a linha do desfazer desta compra, se ela foi desfeita.
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'compra');
    }

    public function newEloquentBuilder($query): Builder
    {
        return new CompraBuilder($query);
    }
}
