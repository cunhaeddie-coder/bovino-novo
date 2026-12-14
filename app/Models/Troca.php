<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A troca de animais, sem dinheiro (RB7, E4-A2.09): os animais que saem (`saem`: `[{animal_id, valor, custo_antes}]`, com o valor
 * combinado repartido entre eles) e os que entram (`entram`: `[{animal_id, custo}]`). Imutável desde a criação (INV-026): o
 * desfazer é um fato novo, em `desfazeres`.
 */
class Troca extends Model
{
    protected $table = 'trocas_animais';

    protected $fillable = ['fazenda_id', 'contraparte', 'fornecedor_id', 'dia', 'valor_combinado', 'saem', 'entram', 'usuario_id', 'chave_idempotencia'];

    protected $casts = [
        'saem' => 'array',
        'entram' => 'array',
        'valor_combinado' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Troca é imutável depois de registrada (INV-026): o desfazer é uma linha nova, nunca uma alteração desta.');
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

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Fornecedor::class);
    }

    /** @return list<int> */
    public function idsQueSaem(): array
    {
        return array_map(fn ($linha) => (int) $linha['animal_id'], $this->saem ?? []);
    }

    /** @return list<int> */
    public function idsQueEntram(): array
    {
        return array_map(fn ($linha) => (int) $linha['animal_id'], $this->entram ?? []);
    }
}
