<?php

namespace App\Models;

use App\Models\Builders\FatoImutavelBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MovimentoPastagemAnimal extends Model
{
    protected $table = 'movimento_pastagem_animais';

    public $timestamps = false;

    protected $fillable = ['movimento_id', 'destino_id', 'animal_id', 'piquete_origem_id'];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Animal do movimento é um fato: não se altera depois de criado.');
        });
        static::deleting(function () {
            throw new LogicException('Animal do movimento é um fato: não se apaga.');
        });
    }

    public function movimento(): BelongsTo
    {
        return $this->belongsTo(MovimentoPastagem::class, 'movimento_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(MovimentoPastagemDestino::class, 'destino_id');
    }

    public function animal(): BelongsTo
    {
        return $this->belongsTo(Animal::class);
    }

    public function piqueteOrigem(): BelongsTo
    {
        return $this->belongsTo(Piquete::class, 'piquete_origem_id');
    }

    public function newEloquentBuilder($query): Builder
    {
        return new FatoImutavelBuilder($query);
    }
}
