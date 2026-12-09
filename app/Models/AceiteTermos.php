<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// DA2/DA8 (etapa 3): o aceite de uma versão dos termos, com o sha256 de cada texto.
class AceiteTermos extends Model
{
    protected $table = 'aceites_termos';

    public $timestamps = false;

    protected $fillable = ['usuario_id', 'versao', 'hash_termos', 'hash_privacidade', 'aceito_em', 'ip', 'user_agent'];

    protected $casts = [
        'aceito_em' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
