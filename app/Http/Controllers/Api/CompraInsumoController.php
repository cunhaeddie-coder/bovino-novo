<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\CompraInsumo;
use App\Models\Usuario;
use App\Services\CompraInsumoService;
use App\Services\DesfazerCompraInsumoService;
use App\Services\EstoqueDoInsumo;
use App\Support\HojeDaFazenda;
use DomainException;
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

        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda((int) $dados['fazenda_id'])) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$dados['fazenda_id']}.");
        }

        $hoje = HojeDaFazenda::de((int) $dados['fazenda_id']);

        $compras = CompraInsumo::where('fazenda_id', $dados['fazenda_id'])
            ->with(['fornecedor:id,nome', 'itens.insumo:id,nome,unidade', 'desfeita.usuario:id,nome'])
            ->orderByDesc('data_compra')
            ->orderByDesc('id')
            ->get()
            ->map(fn (CompraInsumo $compra) => [
                'id' => $compra->id,
                'data_compra' => $compra->data_compra,
                'valor_total' => $compra->valor_total,
                'fornecedor' => $compra->fornecedor ? ['id' => $compra->fornecedor->id, 'nome' => $compra->fornecedor->nome] : null,
                'itens' => $compra->itens->map(fn ($item) => [
                    'insumo' => ['id' => $item->insumo->id, 'nome' => $item->insumo->nome, 'unidade' => $item->insumo->unidade],
                    'quantidade' => $item->quantidade,
                    'valor_unitario' => $item->valor_unitario,
                ])->values(),
                'desfeita' => $compra->desfeita
                    ? ['em' => $compra->desfeita->created_at->format('Y-m-d'), 'por' => $compra->desfeita->usuario?->nome]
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
            'itens.*.quantidade' => ['required', 'numeric'],
            'itens.*.valor_unitario' => ['required', 'numeric'],
            'data_compra' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $this->conferirFornecedorDaFazenda($request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fornecedor_id']);

        $resultado = $this->comprasInsumo->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['fornecedor_id'],
            $dados['itens'],
            $dados['data_compra'],
            $dados['chave_idempotencia']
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
