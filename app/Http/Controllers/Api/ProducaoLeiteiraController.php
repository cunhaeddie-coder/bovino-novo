<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Models\ProducaoLeiteira;
use App\Services\Acesso;
use App\Services\Desfazer\DesfazerProducaoLeiteiraService;
use App\Services\ProducaoLeiteiraService;
use App\Support\Rebanho\Desfeitos;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em ProducaoLeiteiraService, já
 * provado desde o Vertical 14.
 */
class ProducaoLeiteiraController extends Controller
{
    use RecusaCampoDesconhecido;

    public function __construct(private readonly ProducaoLeiteiraService $producoes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $producoes = ProducaoLeiteira::where('fazenda_id', $dados['fazenda_id'])->orderByDesc('data_producao')->get();

        $desfeitas = Desfeitos::de((int) $dados['fazenda_id'], 'producao_leiteira', $producoes->pluck('id'));
        $producoes = $producoes->map(fn (ProducaoLeiteira $p) => array_merge($p->toArray(), ['desfeita' => $desfeitas[$p->id] ?? null]));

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

    public function desfazer(Request $request, int $producao, DesfazerProducaoLeiteiraService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $producao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'producao' => $resultado['producao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
