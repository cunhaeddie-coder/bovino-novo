<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A foto de um envio do campo (até 3, `ordem` de 1 a 3). O arquivo mora no disco privado `campo`. */
class EnvioFoto extends Model
{
    protected $table = 'envio_fotos';

    protected $fillable = ['envio_id', 'ordem', 'caminho', 'bytes', 'tipo'];

    protected $casts = ['ordem' => 'integer', 'bytes' => 'integer'];

    public function envio(): BelongsTo
    {
        return $this->belongsTo(EnvioCampo::class, 'envio_id');
    }
}
