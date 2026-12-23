<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\CompraInsumo;
use App\Services\Acesso;
use App\Services\CompraInsumoService;
use App\Services\DesfazerCompraInsumoService;
use App\Services\EstoqueDoInsumo;
use App\Support\Fiscal\ImpostoNaCompra;
use App\Support\HojeDaFazenda;
use App\Support\Insumo\ConversoesDoInsumo;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em
 * CompraInsumoService, já provado (schema+domínio+concorrência real) desde
 * o Vertical 3.
 */
class CompraInsumoController extends Controller
{
    use ConfereFornecedorDaRota;

    public function __construct(
        private readonly CompraInsumoService $comprasInsumo,
        private readonly DesfazerCompraInsumoService $desfazedor,
        private readonly EstoqueDoInsumo $estoque,
    ) {}

    // DAc4: cada compra com o fornecedor, os itens (com a unidade) e o desfazer.
    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $hoje = HojeDaFazenda::de((int) $dados['fazenda_id']);

        $lidas = CompraInsumo::where('fazenda_id', $dados['fazenda_id'])
            ->with(['fornecedor:id,nome', 'itens.insumo:id,nome,unidade', 'desfeita.usuario:id,nome'])
            ->orderByDesc('data_compra')
            ->orderByDesc('id')
            ->get();

        // PDT-A2: as conversões de todos os insumos da lista numa consulta só.
        $conversoes = ConversoesDoInsumo::dos($lidas->pluck('itens')->flatten()->pluck('insumo_id')->all());

        $impostos = ImpostoNaCompra::parcelas((int) $dados['fazenda_id'], 'compra_insumo_id', $lidas->pluck('id')->all());

        $compras = $lidas
            ->map(fn (CompraInsumo $compra) => [
                'id' => $compra->id,
                'data_compra' => $compra->data_compra,
                'valor_total' => $compra->valor_total,
                'imposto_pago' => $compra->imposto_pago,
                'imposto_parcela' => $impostos[$compra->id] ?? null,
                'fornecedor' => $compra->fornecedor ? ['id' => $compra->fornecedor->id, 'nome' => $compra->fornecedor->nome] : null,
                'itens' => $compra->itens->map(fn ($item) => [
                    'insumo' => ['id' => $item->insumo->id, 'nome' => $item->insumo->nome, 'unidade' => $item->insumo->unidade],
                    // PDT-A2 (DPT5): a unidade em que a compra foi feita e o que o desfazer tira hoje, na unidade de hoje do insumo.
                    'unidade' => $conversoes[$item->insumo_id]->unidade('item', $item->id, $item->insumo->unidade),
                    'quantidade' => $item->quantidade,
                    'quantidade_hoje' => number_format($conversoes[$item->insumo_id]->quantidadeHoje($item->id, $item->quantidade), 2, '.', ''),
                    'valor_unitario' => $item->valor_unitario,
                    'quantidade_embalagens' => $item->quantidade_embalagens,
                    'preco_embalagem' => $item->preco_embalagem,
                    // IM3: a parte deste item no imposto da compra; nulo sem imposto. O custo é o valor do item mais ela.
                    'imposto' => $compra->imposto_pago === null ? null
                        : number_format(ImpostoNaCompra::partesDosItens($compra->imposto_pago, $compra->itens)[$item->id] / 100, 2, '.', ''),
                ])->values(),
                'desfeita' => $compra->desfeita
                    ? ['em' => $hoje->diaDe($compra->desfeita->created_at), 'por' => $compra->desfeita->usuario?->nome]
                    : null,
            ]);

        return response()->json(['compras' => $compras]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'fornecedor_id' => ['required', 'integer'],
            'itens' => ['required', 'array', 'min:1'],
            'itens.*.insumo_id' => ['nullable', 'integer'],
            'itens.*.insumo_novo.nome' => ['nullable', 'string'],
            'itens.*.insumo_novo.unidade' => ['nullable', 'string'],
            'itens.*.insumo_novo.embalagem' => ['nullable', 'string'],
            'itens.*.insumo_novo.embalagem_plural' => ['nullable', 'string'],
            'itens.*.insumo_novo.quantidade_por_embalagem' => ['nullable', 'numeric'],
            // LP22: o item em embalagens manda `quantidade_embalagens` e `preco_embalagem`, sem a quantidade e o valor por unidade.
            'itens.*.quantidade' => ['required_without:itens.*.quantidade_embalagens', 'nullable', 'numeric'],
            'itens.*.valor_unitario' => ['required_without:itens.*.quantidade_embalagens', 'nullable', 'numeric'],
            'itens.*.quantidade_embalagens' => ['nullable', 'numeric'],
            'itens.*.preco_embalagem' => ['nullable', 'numeric'],
            // LP24: o que a tela mostrou; opcional, o site velho não o manda.
            'itens.*.unidade' => ['nullable', 'string'],
            'itens.*.quantidade_por_embalagem' => ['nullable', 'numeric'],
            'data_compra' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            // IM3: os dois opcionais; vazio é não ter imposto, e sem vencimento vale o dia da compra.
            'imposto_pago' => ['nullable', 'numeric'],
            'imposto_vencimento' => ['nullable', 'date_format:Y-m-d'],
        ], ['imposto_pago.numeric' => 'Valor maior que zero, com até 2 casas.']);

        $this->conferirFornecedorDaFazenda($request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fornecedor_id']);

        $resultado = $this->comprasInsumo->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['fornecedor_id'],
            $dados['itens'],
            $dados['data_compra'],
            $dados['chave_idempotencia'],
            isset($dados['imposto_pago']) ? (float) $dados['imposto_pago'] : null,
            $dados['imposto_vencimento'] ?? null
        );

        // DAc4: o estoque lido depois do commit (também no reenvio).
        $estoque = $this->estoque->dosItensDaCompra($resultado['compra']->itens()->orderBy('id')->get());

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'compra' => $resultado['compra'],
            'estoque' => $estoque,
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    // DAc4: desfaz a compra inteira (a compra lançada por engano).
    public function desfazer(Request $request, int $compra)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $compra, $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'compra_insumo_desfeita' => $resultado['desfeita'],
            'estoque' => $this->estoque->dosItensDaCompra($resultado['compra']->itens()->orderBy('id')->get()),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
