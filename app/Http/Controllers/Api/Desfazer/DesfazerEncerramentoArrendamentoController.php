<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerEncerramentoArrendamentoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em DesfazerEncerramentoArrendamentoService (E4-A3.07).
 */
class DesfazerEncerramentoArrendamentoController extends Controller
{
    public function __construct(private readonly DesfazerEncerramentoArrendamentoService $desfazedor) {}

    public function desfazer(Request $request, int $encerramento)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $encerramento, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'encerramento' => $resultado['encerramento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
