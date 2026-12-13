<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerCompraService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em DesfazerCompraService (E4-A1.07).
 */
class DesfazerCompraController extends Controller
{
    public function __construct(private readonly DesfazerCompraService $desfazedor) {}

    public function desfazer(Request $request, int $compra)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $compra, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'compra' => $resultado['compra'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
