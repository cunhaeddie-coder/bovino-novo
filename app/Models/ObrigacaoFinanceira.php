<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ObrigacaoFinanceira extends Model
{
    protected $table = 'obrigacoes_financeiras';

    // status NÃO entra aqui (INV-032) — nunca gravado, sempre computado a
    // partir de formasPagamento(). SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §3,
    // Opção A: venda_id é o terceiro membro do grupo mutuamente exclusivo
    // com compra_id/compra_insumo_id; direcao (a_pagar/a_receber) sempre
    // correlacionada com qual FK está preenchida.
    // SCHEMA-CONTRATO-FOLHA-PAGAMENTO.md §4 — folha_pagamento_id é o 4º
    // membro do mesmo grupo, sempre com direcao=a_pagar.
    // SCHEMA-CONTRATO-ARRENDAMENTO.md §5 — parcela_arrendamento_id é o 5º
    // membro (a parcela específica, não o contrato — um Arrendamento pode
    // ter N parcelas, cada uma com sua própria ObrigacaoFinanceira).
    // SCHEMA-CONTRATO-FRETE-LOGISTICA.md §1 — ordem_frete_id é o 6º membro,
    // sempre com direcao=a_pagar (a Fazenda deve ao Motorista).
    // SCHEMA-CONTRATO-ACERTO-RESCISAO.md §5 — item_acerto_rescisao_id é o
    // 7º membro, sempre com direcao=a_pagar (a Fazenda deve ao ex-Funcionário).
    // Acertos da etapa 2 (DAc2/DAc4) — compra_insumo_desfeita_id é o 8º membro,
    // sempre com direcao=a_receber (o valor da compra desfeita volta à fazenda).
    // Etapa 4 (LC1, DE11) — desfazer_id é o 9º membro, sempre com direcao=a_receber: o dinheiro que
    // volta à fazenda quando um desfazer (a compra de animais) devolve o que foi pago na data.
    protected $fillable = ['fazenda_id', 'compra_id', 'compra_insumo_id', 'venda_id', 'folha_pagamento_id', 'parcela_arrendamento_id', 'ordem_frete_id', 'item_acerto_rescisao_id', 'compra_insumo_desfeita_id', 'desfazer_id', 'direcao', 'valor', 'imposto'];

    protected $casts = [
        'valor' => 'decimal:2',
        'imposto' => 'boolean',
    ];

    protected static function booted(): void
    {
        // SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §3 — compra_id, compra_insumo_id
        // e venda_id são mutuamente exclusivos (exatamente um), mesmo padrão
        // de Animal::booted() (lote_id/custo_aquisicao). direcao precisa
        // corresponder ao lado certo: a_pagar só com compra_id/compra_insumo_id,
        // a_receber só com venda_id. Guard de aplicação, não CHECK de banco
        // (Princípio 4b).
        // SCHEMA-CONTRATO-FRETE-LOGISTICA.md §3 — ordem_frete_id é o 6º
        // membro do grupo, sempre com direcao=a_pagar.
        // SCHEMA-CONTRATO-ACERTO-RESCISAO.md §5 — item_acerto_rescisao_id é
        // o 7º membro, sempre com direcao=a_pagar.
        $regra = function (self $obrigacao) {
            $deCompra = $obrigacao->compra_id !== null;
            $deCompraInsumo = $obrigacao->compra_insumo_id !== null;
            $deVenda = $obrigacao->venda_id !== null;
            $deFolhaPagamento = $obrigacao->folha_pagamento_id !== null;
            $deParcelaArrendamento = $obrigacao->parcela_arrendamento_id !== null;
            $deOrdemFrete = $obrigacao->ordem_frete_id !== null;
            $deItemAcertoRescisao = $obrigacao->item_acerto_rescisao_id !== null;
            $deCompraInsumoDesfeita = $obrigacao->compra_insumo_desfeita_id !== null;
            $deDesfazer = $obrigacao->desfazer_id !== null;
            if (($deCompra ? 1 : 0) + ($deCompraInsumo ? 1 : 0) + ($deVenda ? 1 : 0) + ($deFolhaPagamento ? 1 : 0) + ($deParcelaArrendamento ? 1 : 0) + ($deOrdemFrete ? 1 : 0) + ($deItemAcertoRescisao ? 1 : 0) + ($deCompraInsumoDesfeita ? 1 : 0) + ($deDesfazer ? 1 : 0) !== 1) {
                throw new LogicException(
                    'ObrigacaoFinanceira precisa ter exatamente um entre compra_id, compra_insumo_id, venda_id, folha_pagamento_id, parcela_arrendamento_id, ordem_frete_id, item_acerto_rescisao_id, compra_insumo_desfeita_id e desfazer_id — nunca mais de um, nunca nenhum.'
                );
            }

            $direcaoEsperada = ($deVenda || $deCompraInsumoDesfeita || $deDesfazer) ? 'a_receber' : 'a_pagar';
            if ($obrigacao->direcao !== $direcaoEsperada) {
                throw new LogicException(
                    "ObrigacaoFinanceira de venda_id/compra_insumo_desfeita_id/desfazer_id precisa ter direcao='a_receber'; de compra_id/compra_insumo_id/folha_pagamento_id/parcela_arrendamento_id/ordem_frete_id/item_acerto_rescisao_id precisa ter direcao='a_pagar'."
                );
            }
        };
        static::creating($regra);
        static::updating($regra);
    }

    public function fazenda(): BelongsTo
    {
        return $this->belongsTo(Fazenda::class);
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function compraInsumo(): BelongsTo
    {
        return $this->belongsTo(CompraInsumo::class);
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function folhaPagamento(): BelongsTo
    {
        return $this->belongsTo(FolhaPagamento::class);
    }

    public function parcelaArrendamento(): BelongsTo
    {
        return $this->belongsTo(ParcelaArrendamento::class);
    }

    public function ordemFrete(): BelongsTo
    {
        return $this->belongsTo(OrdemFrete::class);
    }

    public function compraInsumoDesfeita(): BelongsTo
    {
        return $this->belongsTo(CompraInsumoDesfeita::class);
    }

    public function desfazer(): BelongsTo
    {
        return $this->belongsTo(Desfazer::class);
    }

    public function itemAcertoRescisao(): BelongsTo
    {
        return $this->belongsTo(ItemAcertoRescisao::class);
    }

    public function formasPagamento(): HasMany
    {
        return $this->hasMany(FormaPagamento::class);
    }

    // INV-032 — status é sempre derivado das Formas de Pagamento reais,
    // nunca uma coluna gravada. Nenhuma → 'pendente'; todas com pago_em →
    // 'pago'; mistura → 'parcial'. Sem Forma de Pagamento nenhuma (nunca
    // deveria acontecer em dado criado por um Service — todo Service cria
    // ao menos uma) → 'pendente', nunca presume pago por ausência de dado.
    // Etapa 4 (LC8): a parcela cancelada (compra desfeita, venda anulada) não conta, e a conta
    // que ficou só com canceladas não está aberta: 'cancelada'.
    protected function status(): Attribute
    {
        return Attribute::get(function () {
            $formas = $this->relationLoaded('formasPagamento')
                ? $this->formasPagamento
                : $this->formasPagamento()->get();

            if ($formas->isEmpty()) {
                return 'pendente';
            }

            $canceladas = $formas->filter(fn (FormaPagamento $f) => $f->cancelada_em !== null && $f->pago_em === null);
            if ($canceladas->count() === $formas->count()) {
                return 'cancelada';
            }
            $formas = $formas->reject(fn (FormaPagamento $f) => $canceladas->contains('id', $f->id))->values();

            $pagas = $formas->filter(fn (FormaPagamento $f) => $f->pago_em !== null)->count();

            return match (true) {
                $pagas === $formas->count() => 'pago',
                $pagas === 0 => 'pendente',
                default => 'parcial',
            };
        });
    }
}
