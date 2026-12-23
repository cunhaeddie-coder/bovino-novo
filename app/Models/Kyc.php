<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Kyc extends Model
{
    protected $fillable = ['titular_id', 'status', 'motivo_reprovacao', 'verificado_em'];

    protected $casts = [
        'verificado_em' => 'datetime',
    ];

    // DQ13-R: `nao_enviada`, `aprovado` ou `suspenso` (o `reprovado` é de antes e não se grava mais). Kyc é 1:1 com o Titular,
    // onde moram o documento e o nome. Só muda sob a trava exclusiva do titular (ver `Travas`).
    public function titular(): BelongsTo
    {
        return $this->belongsTo(Titular::class);
    }
}
