<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProducaoLeiteira;
use App\Services\Acesso;
use App\Services\ProducaoLeiteiraService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em ProducaoLeiteiraService, já
 * provado desde o Vertical 14.
 */
class ProducaoLeiteiraController extends Controller
{
    public function __construct(private readonly ProducaoLeiteiraService $producoes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $producoes = ProducaoLeiteira::where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_producao')->get();

        return response()->json(['producoes' => $producoes]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_id' => ['nullable', 'integer'],
            'data_producao' => ['required', 'string'],
            'quantidade_total' => ['required', 'numeric'],
            'quantidade_vendida' => ['required', 'numeric'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->producoes->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            isset($dados['animal_id']) ? (int) $dados['animal_id'] : null,
            $dados['data_producao'],
            (float) $dados['quantidade_total'],
            (float) $dados['quantidade_vendida'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'producao' => $resultado['producao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
