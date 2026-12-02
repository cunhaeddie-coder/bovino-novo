<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\Compra;
use App\Models\Usuario;
use App\Services\CompraService;
use App\Services\DetalheNegocioService;
use App\Support\GruposDeAnimais;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em
 * CompraService, já provado (schema+domínio+concorrência real) desde o
 * Vertical 2.
 */
class CompraController extends Controller
{
    use ConfereFornecedorDaRota;

    public function __construct(private readonly CompraService $compras, private readonly DetalheNegocioService $detalhes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda((int) $dados['fazenda_id'])) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$dados['fazenda_id']}.");
        }

        $compras = Compra::where('fazenda_id', $dados['fazenda_id'])
            ->with('fornecedor:id,nome')
            ->withCount('itens as quantidade_animais')
            ->orderByDesc('data_compra')
            ->orderByDesc('id')
            ->get();

        // DA19 — origem pelas ligações gravadas (negociação, fornecedor do sistema).
        $origens = $this->detalhes->origensDasCompras((int) $dados['fazenda_id'], $compras);
        $compras->each(fn (Compra $c) => $c->setAttribute('origem', $origens[$c->id]));

        return response()->json(['compras' => $compras]);
    }

    public function show(Request $request, int $compra)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json([
            'compra' => $this->detalhes->compra($request->user()->id, (int) $dados['fazenda_id'], $compra),
        ]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'fornecedor_id' => ['required', 'integer'],
            // Exatamente um dos dois (DA9): `grupos` é o jeito novo; `valores_por_animal`
            // segue valendo para o site atual até o PR dele.
            'valores_por_animal' => ['required_without:grupos', 'prohibits:grupos', 'array', 'min:1'],
            'valores_por_animal.*' => ['numeric'],
            'grupos' => ['required_without:valores_por_animal', 'array', 'min:1'],
            'data_compra' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $this->conferirFornecedorDaFazenda($request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fornecedor_id']);

        $resultado = $this->compras->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['fornecedor_id'],
            isset($dados['grupos'])
                ? GruposDeAnimais::paraCompra($dados['grupos'])
                : array_map(fn ($v) => (float) $v, $dados['valores_por_animal']),
            $dados['data_compra'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'compra' => $resultado['compra'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
