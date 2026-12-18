<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** A conversão de unidade do insumo, de frascos em doses, por exemplo (DE17, LP25, LP26). Fato imutável (INV-026); o desfazer é o tipo `conversao_insumo`. */
class ConversaoInsumo extends Model
{
    protected $table = 'conversoes_insumo';

    protected $fillable = [
        'fazenda_id', 'insumo_id', 'unidade_antes', 'unidade_depois', 'quantidade_por_embalagem',
        'quantidade_antes', 'quantidade_depois', 'valor_referencia_antes',
        'ultimo_item_compra_id', 'ultimo_consumo_id', 'ultima_compra_desfeita_id', 'ultimo_desfazer_id',
        'usuario_id', 'chave_idempotencia',
    ];

    protected $casts = [
        'quantidade_por_embalagem' => 'decimal:2',
        'quantidade_antes' => 'decimal:2',
        'quantidade_depois' => 'decimal:2',
        'valor_referencia_antes' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A conversão de insumo é imutável depois de registrada (INV-026).');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    // A linha do desfazer desta conversão, se ela foi desfeita (no molde de `Compra::desfeita()`).
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'conversao_insumo');
    }
}
