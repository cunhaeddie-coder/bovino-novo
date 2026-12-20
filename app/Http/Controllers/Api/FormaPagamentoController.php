<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FormaPagamento;
use App\Services\Acesso;
use App\Services\FormaPagamentoService;
use App\Services\OrigemDaConta;
use App\Services\PagamentosDesfeitos;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em
 * FormaPagamentoService, já provado (schema+domínio+concorrência real)
 * desde o Vertical Forma de Pagamento.
 */
class FormaPagamentoController extends Controller
{
    public function __construct(private readonly FormaPagamentoService $formasPagamento) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'status' => ['nullable', 'in:pendente,pago'],
        ]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $query = FormaPagamento::with(OrigemDaConta::RELACOES)
            ->whereHas('obrigacaoFinanceira', fn ($q) => $q->where('fazenda_id', $dados['fazenda_id']));

        if (($dados['status'] ?? null) === 'pendente') {
            $query->pendentes();
        } elseif (($dados['status'] ?? null) === 'pago') {
            $query->whereNotNull('pago_em');
        }

        $origem = app(OrigemDaConta::class);
        $lidas = $query->orderBy('vencimento')->orderBy('id')->get();
        // E4-A1.12 (DE9): cada parcela traz `numero_pagamento` e `cancelada_em` (as colunas) e `pagamentos_desfeitos`.
        $desfeitos = app(PagamentosDesfeitos::class)->das((int) $dados['fazenda_id'], $lidas->pluck('id')->all());
        $formas = $lidas->map(function (FormaPagamento $forma) use ($origem, $desfeitos) {
            $deOnde = $origem->de($forma->obrigacaoFinanceira);
            // As relações servem só para a origem: a resposta segue com a obrigação rasa, como antes.
            $forma->obrigacaoFinanceira->setRelations([]);
            $item = $forma->toArray();
            $item['origem'] = $deOnde;
            $item['pagamentos_desfeitos'] = $desfeitos[$forma->id] ?? [];

            return $item;
        });

        return response()->json(['formas_pagamento' => $formas]);
    }

    public function liquidar(Request $request, int $formaPagamento)
    {
        $dados = $request->validate([
            'meio' => ['nullable', 'in:dinheiro,especie'],
            'animal_id' => ['nullable', 'integer'],
            'cotacao_arroba' => ['nullable', 'numeric'],
            // 1d (DA25) — a conferência de regra (valor positivo com 2 casas, acerto,
            // vencimento) mora no serviço, que responde com a mensagem.
            'valor_animal' => ['nullable', 'numeric'],
            'acerto_diferenca' => ['nullable', 'string'],
            'vencimento_diferenca' => ['nullable', 'string'],
            // DE8, LC22: o dia do pagamento, só `Y-m-d`; sem ele, o dia de hoje da fazenda.
            'pago_em' => ['nullable', 'date_format:Y-m-d'],
            // LC14 (padrão da LSV4): a chave do clique, opcional; o reenvio com ela responde "já paga" mesmo depois de um desfazer.
            'chave_idempotencia' => ['nullable', 'string'],
        ]);

        $resultado = $this->formasPagamento->liquidar(
            $request->user()->id,
            $formaPagamento,
            $dados['animal_id'] ?? null,
            isset($dados['cotacao_arroba']) ? (float) $dados['cotacao_arroba'] : null,
            $dados['meio'] ?? 'dinheiro',
            isset($dados['valor_animal']) ? (float) $dados['valor_animal'] : null,
            $dados['acerto_diferenca'] ?? null,
            $dados['vencimento_diferenca'] ?? null,
            $dados['pago_em'] ?? null,
            $dados['chave_idempotencia'] ?? null
        );

        return response()->json([
            'ja_liquidada' => $resultado['ja_liquidada'],
            'forma_pagamento' => $resultado['forma_pagamento'],
            'troca' => $resultado['troca'],
        ]);
    }

    public function update(Request $request, int $formaPagamento)
    {
        $dados = $request->validate([
            'nome' => ['nullable', 'string'],
            'valor' => ['nullable', 'numeric', 'gt:0'],
            'unidade' => ['nullable', 'in:dinheiro,arroba'],
            'vencimento' => ['nullable', 'string'],
        ]);

        $forma = $this->formasPagamento->editar($request->user()->id, $formaPagamento, $dados);

        return response()->json(['forma_pagamento' => $forma]);
    }
}
