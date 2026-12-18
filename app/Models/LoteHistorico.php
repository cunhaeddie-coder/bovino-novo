<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoteHistorico extends Model
{
    protected $table = 'lote_historico';

    public const UPDATED_AT = null;

    protected $fillable = ['fazenda_id', 'lote_id', 'usuario_id', 'tipo', 'animal_ids', 'chave_idempotencia', 'lote_operacao_id'];

    protected $casts = [
        'animal_ids' => 'array',
    ];

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function operacao(): BelongsTo
    {
        return $this->belongsTo(LoteOperacao::class, 'lote_operacao_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
