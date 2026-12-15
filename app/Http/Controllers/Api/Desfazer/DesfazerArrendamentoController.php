<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerArrendamentoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em DesfazerArrendamentoService (E4-A3.06).
 */
class DesfazerArrendamentoController extends Controller
{
    public function __construct(private readonly DesfazerArrendamentoService $desfazedor) {}

    public function desfazer(Request $request, int $arrendamento)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $arrendamento, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'arrendamento' => $resultado['arrendamento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
