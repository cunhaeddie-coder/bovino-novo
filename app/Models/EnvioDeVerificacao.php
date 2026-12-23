<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** O envio aprovado da verificação (DQ13-R): quem declarou, quando, o documento e os textos. Só de inserir. */
class EnvioDeVerificacao extends Model
{
    protected $table = 'envios_de_verificacao';

    protected $fillable = [
        'titular_id', 'usuario_id', 'nome', 'tipo_documento', 'documento', 'declaracao_uso', 'declaracao_ibama', 'enviado_em',
        'chave_idempotencia',
    ];

    protected $casts = [
        'enviado_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('O envio da verificação é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('O envio da verificação é um fato: não se apaga.');
        });
    }

    public function titular(): BelongsTo
    {
        return $this->belongsTo(Titular::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
