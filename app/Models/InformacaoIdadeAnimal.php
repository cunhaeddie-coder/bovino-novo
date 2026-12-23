<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Um animal de uma idade informada: o dia do nascimento estimado e o que valia antes. Imutável, como a operação. */
class InformacaoIdadeAnimal extends Model
{
    protected $table = 'informacao_idade_animais';

    public $timestamps = false;

    protected $fillable = ['informacao_id', 'animal_id', 'nascimento_estimado', 'nascimento_antes'];

    protected $casts = [
        'nascimento_estimado' => 'date',
        'nascimento_antes' => 'date',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('A idade informada é um fato: não se altera depois de criada.');
        });
        static::deleting(function () {
            throw new LogicException('A idade informada é um fato: não se apaga.');
        });
    }

    public function informacao(): BelongsTo
    {
        return $this->belongsTo(InformacaoDeIdade::class, 'informacao_id');
    }

    public function animal(): BelongsTo
    {
        return $this->belongsTo(Animal::class);
    }
}
