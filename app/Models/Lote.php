<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lote extends Model
{
    // E4 (DA10/DA11): quantidade, soma e média do lote são lidas dos animais
    // ativos, nunca guardadas. qtd_animais e custo_aquisicao ficam no banco
    // até a migração do 4b, mas o código novo não as lê nem grava: fora do
    // fillable e escondidas.
    protected $fillable = ['fazenda_id', 'nome', 'desfeito_em'];

    protected $hidden = ['qtd_animais', 'custo_aquisicao'];

    protected $casts = [
        'desfeito_em' => 'datetime',
    ];

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function animais(): HasMany
    {
        return $this->hasMany(Animal::class);
    }

    public function historico(): HasMany
    {
        return $this->hasMany(LoteHistorico::class);
    }
}
