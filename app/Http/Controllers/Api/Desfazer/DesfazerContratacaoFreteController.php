<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerContratacaoFreteService;
use App\Services\LeiturasDoFrete;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em DesfazerContratacaoFreteService (E4-A6.09).
 */
class DesfazerContratacaoFreteController extends Controller
{
    public function __construct(private readonly DesfazerContratacaoFreteService $desfazedor, private readonly LeiturasDoFrete $leituras) {}

    public function desfazer(Request $request, int $ordemFrete)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $ordemFrete, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => ['id' => $resultado['desfazer']->id, 'tipo' => $resultado['desfazer']->tipo, 'chave_idempotencia' => $resultado['desfazer']->chave_idempotencia, 'motivo' => $resultado['desfazer']->motivo],
            'ordem_frete' => $this->leituras->umaDaFazenda($resultado['ordem_frete']),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
