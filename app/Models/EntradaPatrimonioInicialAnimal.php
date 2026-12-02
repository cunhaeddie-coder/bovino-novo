<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntradaPatrimonioInicialAnimal extends Model
{
    protected $table = 'entrada_patrimonio_inicial_animais';

    public $timestamps = false;

    protected $fillable = [
        'entrada_id', 'animal_id', 'valor_declarado',
        'sexo_declarado', 'categoria_declarada', 'raca_declarada',
    ];

    protected $casts = [
        'valor_declarado' => 'decimal:2',
    ];

    public function entrada(): BelongsTo
    {
        return $this->belongsTo(EntradaPatrimonioInicial::class, 'entrada_id');
    }

    public function animal(): BelongsTo
    {
        return $this->belongsTo(Animal::class);
    }
}
