<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConversaoInsumoService;
use App\Services\Desfazer\DesfazerConversaoInsumoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (LP25, LP28): passar a contar pela unidade de dentro e desfazer a mudança. Toda regra mora em
 * `ConversaoInsumoService` e `Desfazer\DesfazerConversaoInsumoService`.
 */
class ConversaoInsumoController extends Controller
{
    public function __construct(
        private readonly ConversaoInsumoService $conversoes,
        private readonly DesfazerConversaoInsumoService $desfazedor,
    ) {}

    public function store(Request $request, int $insumo)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'unidade_nova' => ['required', 'string'],
            'quantidade_por_embalagem' => ['required', 'numeric'],
            'embalagem' => ['nullable', 'string'],
            'embalagem_plural' => ['nullable', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->conversoes->converter(
            $request->user()->id, (int) $dados['fazenda_id'], $insumo, $dados['unidade_nova'], $dados['quantidade_por_embalagem'],
            $dados['embalagem'] ?? null, $dados['embalagem_plural'] ?? null, $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'conversao' => $resultado['conversao'],
            'insumo' => $resultado['insumo'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $conversao)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $conversao, $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'conversao' => $resultado['conversao'],
            'insumo' => $resultado['insumo'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
