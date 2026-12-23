<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A desmama (RB2): o fato de passar bezerros para garrote e novilha, com o antes e o depois de cada um. Imutável (INV-026). */
class Desmama extends Model
{
    protected $table = 'desmamas';

    protected $fillable = ['fazenda_id', 'dia', 'animal_ids', 'valores', 'usuario_id', 'chave_idempotencia', 'motivo'];

    protected $casts = [
        'animal_ids' => 'array',
        'valores' => 'array',
        'dia' => 'date',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Desmama é imutável depois de registrada (INV-026): o desfazer é um fato novo.');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class);
    }
}
