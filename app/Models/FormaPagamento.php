<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

class FormaPagamento extends Model
{
    protected $table = 'formas_pagamento';

    protected $fillable = [
        'obrigacao_financeira_id', 'nome', 'unidade', 'valor', 'data', 'vencimento',
        'pago_em', 'meio_liquidacao', 'cotacao_arroba_na_liquidacao', 'valor_liquidado_reais', 'animal_id',
        'valor_troca', 'diferenca_de_forma_pagamento_id', 'numero_pagamento', 'cancelada_em', 'diferenca_do_pagamento',
    ];

    protected $casts = [
        'valor' => 'decimal:2',
        'data' => 'date',
        'vencimento' => 'date',
        'pago_em' => 'date',
        'cotacao_arroba_na_liquidacao' => 'decimal:2',
        'valor_liquidado_reais' => 'decimal:2',
        'valor_troca' => 'decimal:2',
        'cancelada_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        // SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §4/§5 — guards de aplicação,
        // não CHECK de banco (Princípio 4b).
        $regra = function (self $forma) {
            if (! in_array($forma->unidade, ['dinheiro', 'arroba'], true)) {
                throw new LogicException("FormaPagamento.unidade precisa ser 'dinheiro' ou 'arroba', nunca outro valor.");
            }

            // DA9 (A6) — parcela de valor zero ou negativo nunca existe,
            // nem na criação nem na edição.
            if ($forma->valor === null || (float) $forma->valor <= 0) {
                throw new LogicException('FormaPagamento.valor precisa ser maior que zero.');
            }

            if ($forma->meio_liquidacao !== null && ! in_array($forma->meio_liquidacao, ['dinheiro', 'especie'], true)) {
                throw new LogicException("FormaPagamento.meio_liquidacao precisa ser null, 'dinheiro' ou 'especie'.");
            }

            // §5 — liquidação em espécie sempre referencia o item entregue,
            // mas só depois de liquidada: quando é a Fazenda quem RECEBE
            // (direcao=a_receber), o Animal só existe a partir da própria
            // liquidação (FormaPagamentoService::liquidar()) — exigir
            // animal_id antes disso tornaria essa direção impossível de
            // declarar. meio_liquidacao=especie já pago sem animal_id
            // continua sempre inválido.
            if ($forma->meio_liquidacao === 'especie' && $forma->pago_em !== null && $forma->animal_id === null) {
                throw new LogicException('FormaPagamento paga com meio_liquidacao=especie precisa de animal_id.');
            }

            // §2 — cotação/valor liquidado só existem depois de liquidada,
            // nunca antes (arroba não tem valor em R$ até a conversão real).
            if ($forma->pago_em === null && ($forma->cotacao_arroba_na_liquidacao !== null || $forma->valor_liquidado_reais !== null)) {
                throw new LogicException('cotacao_arroba_na_liquidacao/valor_liquidado_reais só podem existir depois de pago_em preenchido.');
            }

            // §4 — arroba liquidada em dinheiro precisa da cotação pra
            // derivar valor_liquidado_reais; nunca digitado direto (§2).
            if ($forma->unidade === 'arroba' && $forma->pago_em !== null && $forma->cotacao_arroba_na_liquidacao === null) {
                throw new LogicException('FormaPagamento em arroba liquidada precisa de cotacao_arroba_na_liquidacao.');
            }

            // DA26 (1d) — o animal sempre cobre a parte quitada: espécie paga
            // exige valor_troca > 0 e >= valor_liquidado_reais; valor_troca
            // só existe em espécie já paga.
            if ($forma->valor_troca !== null && ($forma->meio_liquidacao !== 'especie' || $forma->pago_em === null)) {
                throw new LogicException('FormaPagamento.valor_troca só existe com meio_liquidacao=especie e pago_em preenchido.');
            }
            if ($forma->meio_liquidacao === 'especie' && $forma->pago_em !== null) {
                if ($forma->valor_troca === null || (float) $forma->valor_troca <= 0) {
                    throw new LogicException('FormaPagamento paga com meio_liquidacao=especie precisa de valor_troca maior que zero.');
                }
                if (round((float) $forma->valor_troca, 2) < round((float) $forma->valor_liquidado_reais, 2)) {
                    throw new LogicException('FormaPagamento.valor_troca não pode ser menor que valor_liquidado_reais: o animal cobre a parte quitada.');
                }
            }

            // DA26 — a diferença da troca é sempre em reais e nunca de si mesma.
            if ($forma->diferenca_de_forma_pagamento_id !== null) {
                if ($forma->unidade !== 'dinheiro') {
                    throw new LogicException('A diferença da troca é sempre em dinheiro.');
                }
                if ($forma->id !== null && (int) $forma->diferenca_de_forma_pagamento_id === (int) $forma->id) {
                    throw new LogicException('A diferença da troca não pode acertar a própria parcela.');
                }
                // LC9: o número do pagamento que gerou a diferença vai no UNIQUE composto. Quem cria a diferença diz
                // o número (o `liquidar` e o `DeclaraParcelas` sempre dizem); a reserva é o do pagamento em curso da
                // parcela de origem (no mínimo 1) e não é o caminho de nenhum serviço.
                if ($forma->diferenca_do_pagamento === null) {
                    $numero = (int) DB::table('formas_pagamento')->where('id', $forma->diferenca_de_forma_pagamento_id)->value('numero_pagamento');
                    $forma->diferenca_do_pagamento = max(1, $numero);
                }
            } elseif ($forma->diferenca_do_pagamento !== null) {
                throw new LogicException('diferenca_do_pagamento só existe numa diferença da troca (com diferenca_de_forma_pagamento_id).');
            }
        };
        static::creating($regra);
        static::creating(function (self $forma) {
            // DE9: a parcela que já nasce paga (à vista, a "Troca: …", a volta do dinheiro) foi paga uma vez.
            if ($forma->pago_em !== null && (int) $forma->numero_pagamento === 0) {
                $forma->numero_pagamento = 1;
            }
        });
        static::updating($regra);
    }

    /**
     * A chave do pagamento número `$numero` da parcela (DE9): o 1º mantém `forma-pagamento-{id}` (nada gravado muda), o
     * n ≥ 2 usa `forma-pagamento-{id}:pagamento-{n}`. O `$sufixo` entra no fim (`:desfeito`, `:especie`, `:recebimento`).
     */
    public static function chaveDoPagamento(int $id, int $numero, string $sufixo = ''): string
    {
        return ($numero <= 1 ? "forma-pagamento-{$id}" : "forma-pagamento-{$id}:pagamento-{$numero}").$sufixo;
    }

    /**
     * O payload de `forma_pagamento_liquidada` (LC12), num lugar só: todo emissor o usa, para a Carteira lançar o pagamento
     * (número, dia e valor em reais) que o evento conta, nunca o estado de depois de um desfazer ou de um pagamento novo.
     * `$forma` é a parcela já paga; `$extra` entra por cima (a troca, por exemplo).
     *
     * @return array<string, mixed>
     */
    public static function payloadDaLiquidacao(self $forma, array $extra = []): array
    {
        $forma->loadMissing('obrigacaoFinanceira');

        return $extra + [
            'tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $forma->id,
            'obrigacao_financeira_id' => $forma->obrigacao_financeira_id, 'fazenda_id' => (int) $forma->obrigacaoFinanceira->fazenda_id,
            'numero_pagamento' => (int) $forma->numero_pagamento, 'pago_em' => $forma->pago_em->toDateString(),
            'valor_em_reais' => round((float) $forma->valor_liquidado_reais, 2),
        ];
    }

    // LC8: "pendente" é sem pagamento e sem cancelamento, num escopo só. A parcela cancelada
    // (compra desfeita, venda anulada, diferença da troca desfeita) não aparece em Pendentes.
    public function scopePendentes(Builder $query): Builder
    {
        return $query->whereNull('pago_em')->whereNull('cancelada_em');
    }

    public function obrigacaoFinanceira(): BelongsTo
    {
        return $this->belongsTo(ObrigacaoFinanceira::class);
    }

    public function animal(): BelongsTo
    {
        return $this->belongsTo(Animal::class);
    }
}
