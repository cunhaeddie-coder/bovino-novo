<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

// DA2/DA3 (etapa 3): histórico da conta. Só se acrescenta; nunca se altera
// nem se apaga um evento.
class EventoConta extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'eventos_conta';

    protected $fillable = ['usuario_id', 'autor_id', 'tipo', 'dados', 'ip', 'user_agent'];

    protected $casts = [
        'dados' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('O histórico da conta não pode ser alterado.'));
        static::deleting(fn () => throw new LogicException('O histórico da conta não pode ser apagado.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'autor_id');
    }
}
