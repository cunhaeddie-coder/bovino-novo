<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Uma linha do histórico da taxa da venda (IM1, DQ10): a taxa, o dia a partir do qual vale, o "quem paga" padrão e quem gravou.
 * Só de inserir. O `vale_a_partir_de` é lido e gravado como texto "AAAA-MM-DD".
 */
class TaxaDaVendaHistorico extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'taxas_da_venda';

    protected $fillable = ['fazenda_id', 'taxa', 'vale_a_partir_de', 'quem_paga_padrao', 'usuario_id'];

    protected $casts = [
        'taxa' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A taxa da venda é um fato: não se altera depois de criada.');
        });
        static::deleting(function () {
            throw new LogicException('A taxa da venda é um fato: não se apaga.');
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
}
