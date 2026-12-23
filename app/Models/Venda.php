<?php

namespace App\Models;

use App\Models\Builders\VendaBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Venda extends Model
{
    protected $fillable = [
        'fazenda_id', 'venda_original_id', 'chave_idempotencia', 'animal_ids', 'data_venda',
        'valor_bruto', 'cpv', 'deducao_fiscal', 'fiscal_e_premissa', 'receita_liquida', 'anulacao', 'quem_paga_imposto',
    ];

    protected $casts = [
        'animal_ids' => 'array',
        'data_venda' => 'datetime',
        'valor_bruto' => 'decimal:2',
        'cpv' => 'decimal:2',
        'deducao_fiscal' => 'decimal:2',
        'fiscal_e_premissa' => 'boolean',
        'receita_liquida' => 'decimal:2',
        'anulacao' => 'boolean',
    ];

    protected static function booted(): void
    {
        // INV-026 / SCHEMA-CONTRATO-VENDA.md §5 — nenhuma venda tem caminho de
        // UPDATE no domínio. Correção é sempre uma NOVA linha (venda_original_id).
        static::updating(function () {
            throw new LogicException(
                'Venda é imutável depois de criada (INV-026) — correção deve criar uma nova linha, nunca alterar esta.'
            );
        });

        // GATE-DECISAO-DOMINIO-DATA-HORA.md — decisão direta do produtor
        // (04/09/2026): venda precisa constar com data e hora, sem exceção —
        // mesma disciplina de INV-033 (vencimento de Forma de Pagamento).
        // Nullable no schema (Princípio 4b), obrigatório por guard.
        static::creating(function (self $venda) {
            if ($venda->data_venda === null) {
                throw new LogicException('Venda precisa de data_venda preenchida (data e hora reais do fato) — nunca nula.');
            }
        });
    }

    /** O que o comprador paga (IM2): o bruto, menos o imposto quando é ele que desconta. A venda de antes conta como `vendedor`. */
    public function valorAReceber(): float
    {
        $bruto = (float) $this->valor_bruto;

        return round($this->quem_paga_imposto === 'comprador' ? $bruto - (float) $this->deducao_fiscal : $bruto, 2);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    // venda_original_id aponta pra versão que esta corrige (decisão do
    // produtor, 28/10/2026, V2: correções encadeiam, cada uma sobre a
    // versão atual). Numa venda nunca corrigida, é a própria original.
    public function original(): BelongsTo
    {
        return $this->belongsTo(Venda::class, 'venda_original_id');
    }

    public function correcao(): HasOne
    {
        return $this->hasOne(Venda::class, 'venda_original_id');
    }

    // V1 (28/10/2026): a venda vale uma vez só, pela versão atual — a que
    // nenhuma correção substituiu. Listas, receita e relatórios usam esta.
    public function scopeAtuais(Builder $query): Builder
    {
        return $query->whereDoesntHave('correcao');
    }

    public function obrigacaoFinanceira(): HasOne
    {
        return $this->hasOne(ObrigacaoFinanceira::class);
    }

    // SCHEMA-CONTRATO-INTELIGENCIA-MERCADO.md §1 — resolve a lacuna que
    // SCHEMA-CONTRATO-VENDA.md §11 já tinha nomeado: consulta pelo lado do
    // Animal. Populada por VendaService::registrar()/corrigir(), nunca
    // reconstruída a partir de animal_ids em tempo de leitura.
    public function animais(): BelongsToMany
    {
        return $this->belongsToMany(Animal::class, 'venda_animal')->withPivot('custo');
    }

    public function newEloquentBuilder($query): Builder
    {
        return new VendaBuilder($query);
    }
}
