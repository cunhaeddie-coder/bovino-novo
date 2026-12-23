<?php

namespace App\Models;

use App\Support\MotivoDaSuspensao;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Uma suspensão da verificação (DQ13-R). Fica guardada: depois de criada, só a reativação a muda, uma vez, preenchendo
 * `reativada_em` e `reativada_por_usuario_id`.
 */
class SuspensaoDeVerificacao extends Model
{
    private const DA_REATIVACAO = ['reativada_em', 'reativada_por_usuario_id'];

    protected $table = 'suspensoes_de_verificacao';

    protected $fillable = [
        'titular_id', 'envio_id', 'motivo', 'suspensa_em', 'suspensa_por_usuario_id', 'reativada_em', 'reativada_por_usuario_id',
    ];

    protected $casts = [
        'suspensa_em' => 'datetime',
        'reativada_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $suspensao) {
            if (! MotivoDaSuspensao::valido((string) $suspensao->motivo)) {
                throw new LogicException('SuspensaoDeVerificacao.motivo precisa ser um de: '.implode(', ', array_keys(MotivoDaSuspensao::TEXTOS)).'.');
            }
        });
        static::updating(function (self $suspensao) {
            if (array_diff(array_keys($suspensao->getDirty()), self::DA_REATIVACAO) !== []) {
                throw new LogicException('Da suspensão só mudam reativada_em e reativada_por_usuario_id.');
            }
            if ($suspensao->getRawOriginal('reativada_em') !== null) {
                throw new LogicException('A suspensão já foi reativada: a reativação não se altera.');
            }
        });
        static::deleting(function () {
            throw new LogicException('A suspensão é um fato: não se apaga.');
        });
    }

    public function titular(): BelongsTo
    {
        return $this->belongsTo(Titular::class);
    }

    public function envio(): BelongsTo
    {
        return $this->belongsTo(EnvioDeVerificacao::class, 'envio_id');
    }
}
