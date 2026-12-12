<?php

namespace App\Models;

use App\Support\HorarioDaFazenda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Fazenda extends Model
{
    protected $fillable = ['nome', 'estado', 'fuso', 'titular_id', 'criada_por_id', 'chave_idempotencia', 'descricao', 'logo_url', 'website', 'raca_principal', 'slug', 'ativo', 'apagada_em', 'apagada_por_id'];

    protected $casts = [
        'ativo' => 'boolean',
        'apagada_em' => 'datetime',
    ];

    /** DAr13/INV-071: ninguém grava um estado sem o horário certo (a última barreira). */
    protected static function booted(): void
    {
        static::saving(fn (Fazenda $fazenda) => HorarioDaFazenda::acertar($fazenda));
    }

    // SCHEMA-CONTRATO-TITULAR.md §3 - titular_id pode ser sobrescrito
    // (trocar de Titular substitui o anterior, sem historico nesta rodada).
    /** DA11: a fazenda apagada fica no banco, mas não é de ninguém (DA15). */
    public function scopeNaoApagadas(Builder $consulta): void
    {
        $consulta->whereNull('apagada_em');
    }

    /** O nome para uma frase: "Fazenda Boa Esperança"; quem já se chama "Fazenda Alegria" não repete a palavra. */
    public function nomeNaFrase(): string
    {
        return preg_match('/^fazenda\b/iu', $this->nome) ? $this->nome : "Fazenda {$this->nome}";
    }

    public function titular(): BelongsTo
    {
        return $this->belongsTo(Titular::class);
    }

    public function papeis(): HasMany
    {
        return $this->hasMany(Papel::class);
    }

    public function animais(): HasMany
    {
        return $this->hasMany(Animal::class);
    }

    public function vendas(): HasMany
    {
        return $this->hasMany(Venda::class);
    }

    public function transferenciasEnviadas(): HasMany
    {
        return $this->hasMany(TransferenciaFazenda::class, 'fazenda_origem_id');
    }

    public function transferenciasRecebidas(): HasMany
    {
        return $this->hasMany(TransferenciaFazenda::class, 'fazenda_destino_id');
    }
}
