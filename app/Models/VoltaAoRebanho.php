<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** "O animal voltou" (RB3, LC2.17): o animal sumido que volta a `ativo`. Fato imutável (INV-026); a volta não tem desfazer. */
class VoltaAoRebanho extends Model
{
    protected $table = 'voltas_ao_rebanho';

    protected $fillable = ['fazenda_id', 'animal_id', 'morte_id', 'dia', 'usuario_id', 'chave_idempotencia'];

    protected $casts = [
        'dia' => 'date',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A volta ao rebanho é imutável depois de registrada (INV-026).');
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }
}
