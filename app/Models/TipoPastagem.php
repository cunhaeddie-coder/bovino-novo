<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TipoPastagem extends Model
{
    protected $table = 'tipos_pastagem';

    protected $fillable = ['fazenda_id', 'nome', 'arquivado_em'];

    protected $casts = ['arquivado_em' => 'datetime'];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function piquetes(): HasMany
    {
        return $this->hasMany(Piquete::class, 'tipo_pastagem_id');
    }
}
