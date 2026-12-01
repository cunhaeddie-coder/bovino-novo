<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;

class Fornecedor extends Model
{
    protected $table = 'fornecedores';

    // chave_sistema: só o fornecedor genérico do sistema tem (DA8b); fora do
    // fillable, nunca vem de formulário. Ver Fornecedor::genericoDeAnimalRecebido().
    protected $fillable = ['nome', 'fazenda_id'];

    public const CHAVE_ANIMAL_RECEBIDO = 'animal-recebido-em-pagamento';

    /**
     * Fornecedor genérico (um só, externo, sem fazenda) das compras de animal
     * recebido em pagamento. firstOrCreate com releitura no catch da UNIQUE;
     * chamar FORA de transação aberta (dentro dela a releitura veria a foto
     * antiga do MySQL).
     */
    public static function genericoDeAnimalRecebido(): self
    {
        try {
            return static::where('chave_sistema', self::CHAVE_ANIMAL_RECEBIDO)->first()
                ?? static::forceCreate(['nome' => 'Animal recebido em pagamento', 'chave_sistema' => self::CHAVE_ANIMAL_RECEBIDO]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                return static::where('chave_sistema', self::CHAVE_ANIMAL_RECEBIDO)->firstOrFail();
            }
            throw $e;
        }
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class);
    }

    public function comprasInsumo(): HasMany
    {
        return $this->hasMany(CompraInsumo::class);
    }

    // SCHEMA-CONTRATO-MARKETPLACE.md §1 — nullable: NULL é fornecedor externo
    // (comportamento original, intocado); preenchido representa a Fazenda
    // vendedora numa ponte de Marketplace, sempre reaproveitado via
    // firstOrCreate(), nunca duplicado por Fazenda.
    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }
}
