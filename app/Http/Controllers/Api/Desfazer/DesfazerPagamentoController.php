<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerPagamentoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em DesfazerPagamentoService (E4-A1.08).
 */
class DesfazerPagamentoController extends Controller
{
    public function __construct(private readonly DesfazerPagamentoService $desfazedor) {}

    public function desfazer(Request $request, int $forma)
    {
        $dados = $request->validate([
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, $forma, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'forma_pagamento' => $resultado['forma_pagamento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
