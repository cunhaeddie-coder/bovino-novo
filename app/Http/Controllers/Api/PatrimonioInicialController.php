<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PatrimonioInicialService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (DA8): toda regra mora em PatrimonioInicialService e na
 * validação dos grupos (GruposDeAnimais).
 */
class PatrimonioInicialController extends Controller
{
    public function __construct(private readonly PatrimonioInicialService $servico) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json([
            'entradas' => $this->servico->listar($request->user()->id, (int) $dados['fazenda_id']),
        ]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'data_referencia' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
            'grupos' => ['required', 'array', 'min:1'],
        ]);

        $resultado = $this->servico->registrar(
            $request->user()->id,
            (int) $dados['fazenda_id'],
            $dados['grupos'],
            $dados['data_referencia'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'entrada' => array_merge($resultado['entrada']->toArray(), [
                'data_referencia' => $resultado['entrada']->data_referencia->toDateString(),
            ]),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
