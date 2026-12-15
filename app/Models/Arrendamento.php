<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Arrendamento extends Model
{
    protected $table = 'arrendamentos';

    protected $fillable = ['fazenda_id', 'fornecedor_id', 'valor_total', 'periodicidade', 'data_inicio', 'data_fim', 'chave_idempotencia', 'valor_parcela', 'numero_parcelas', 'primeiro_vencimento', 'parcelas_antes'];

    protected $casts = [
        'valor_total' => 'decimal:2',
        'data_inicio' => 'datetime',
        'data_fim' => 'datetime',
        'valor_parcela' => 'decimal:2',
        'numero_parcelas' => 'integer',
        'primeiro_vencimento' => 'date',
        'parcelas_antes' => 'integer',
    ];

    protected static function booted(): void
    {
        // SCHEMA-CONTRATO-ARRENDAMENTO.md §7 — mesma disciplina padrão dos
        // 11 verticais anteriores (INV-026): imutável desde a criação. O
        // "muda a cada parcela gerada" de MAPA-DOMINIO.md é observável via
        // ParcelaArrendamento, nunca uma edição deste registro.
        static::updating(function () {
            throw new LogicException(
                'Arrendamento é imutável depois de registrado (mesma disciplina de INV-026) — correção deve criar um novo registro, nunca alterar este.'
            );
        });
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    // PA9: a linha do desfazer deste contrato, se ele foi desfeito (o molde de `Compra::desfeita()`).
    public function desfeita(): HasOne
    {
        return $this->hasOne(Desfazer::class, 'registro_id')->where('tipo', 'arrendamento');
    }

    public function parcelas(): HasMany
    {
        return $this->hasMany(ParcelaArrendamento::class);
    }

    // PA10: os encerramentos deste contrato (o ativo é o que não tem `desfeita`).
    public function encerramentos(): HasMany
    {
        return $this->hasMany(EncerramentoArrendamento::class);
    }
}
