<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Controller;
use App\Services\CorrecaoCadastroService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.09, LC2.1, LC2.27): toda decisão mora em `CorrecaoCadastroService`. O corpo leva só os campos que mudam;
 * campo que a rota não conhece é recusado pelo serviço (422), nunca ignorado.
 */
class CorrecaoCadastroController extends Controller
{
    public function corrigir(Request $request, int $animal, CorrecaoCadastroService $correcoes)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string'],
        ]);

        $resultado = $correcoes->corrigir(
            $request->user()->id, (int) $dados['fazenda_id'], $animal,
            $request->except(['fazenda_id', 'chave_idempotencia', 'motivo']), $dados['motivo'] ?? null, $dados['chave_idempotencia'],
        );

        return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
