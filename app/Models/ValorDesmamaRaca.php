<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** O valor de desmama de uma raça na fazenda (VD3). `raca_normalizada` (sem maiúscula e acento) é única por fazenda. */
class ValorDesmamaRaca extends Model
{
    protected $table = 'valores_desmama_raca';

    protected $fillable = ['fazenda_id', 'raca', 'raca_normalizada', 'valor_macho', 'valor_femea'];

    protected $casts = [
        'valor_macho' => 'decimal:2',
        'valor_femea' => 'decimal:2',
    ];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }
}
