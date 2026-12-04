<?php

namespace App\Models;

use App\Models\Builders\FatoImutavelBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MovimentoPastagemDestino extends Model
{
    protected $table = 'movimento_pastagem_destinos';

    public $timestamps = false;

    protected $fillable = ['movimento_id', 'piquete_id', 'descanso', 'dias_vazio', 'prazo_descanso'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Destino do movimento é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('Destino do movimento é um fato: não se apaga.');
        });
    }

    public function movimento(): BelongsTo
    {
        return $this->belongsTo(MovimentoPastagem::class, 'movimento_id');
    }

    public function piquete(): BelongsTo
    {
        return $this->belongsTo(Piquete::class);
    }

    public function newEloquentBuilder($query): Builder
    {
        return new FatoImutavelBuilder($query);
    }
}
