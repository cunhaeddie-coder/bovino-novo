<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Insumo extends Model
{
    // DAc2/DAc3 (acertos da etapa 2): a lista é do sistema, para todas as fazendas.
    public const UNIDADES = ['dose', 'ml', 'litro', 'kg', 'saco', 'frasco', 'unidade', 'm'];

    protected $fillable = [
        'fazenda_id', 'nome', 'quantidade', 'valor_referencia', 'unidade',
        'embalagem', 'embalagem_plural', 'quantidade_por_embalagem', 'preco_embalagem_referencia',
    ];

    protected $casts = [
        'quantidade' => 'decimal:2',
        'valor_referencia' => 'decimal:2',
        'quantidade_por_embalagem' => 'decimal:2',
        'preco_embalagem_referencia' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // Princípio 4b: anulável no banco; nulo vale só para o insumo antigo
        // ("sem unidade"). Qualquer outro valor fora da lista é recusado.
        $regra = function (self $insumo) {
            if ($insumo->unidade !== null && ! in_array($insumo->unidade, self::UNIDADES, true)) {
                throw new LogicException('Unidade de insumo inválida: use '.implode(', ', self::UNIDADES).'.');
            }
        };
        static::creating($regra);
        static::updating($regra);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function itensDeCompra(): HasMany
    {
        return $this->hasMany(CompraInsumoItem::class);
    }
}
