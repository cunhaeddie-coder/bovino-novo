<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// DA2 (etapa 3): link de uso único enviado por e-mail. O token nunca é
// guardado em claro, só o sha256 em token_hash.
class LinkDaConta extends Model
{
    protected $table = 'links_da_conta';

    protected $fillable = ['usuario_id', 'finalidade', 'email_destino', 'token_hash', 'expira_em'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expira_em' => 'datetime',
        'usado_em' => 'datetime',
        'invalidado_em' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
