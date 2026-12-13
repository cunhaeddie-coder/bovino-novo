<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerTransferenciaService;
use App\Services\TransferenciaFazendaService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.08, LC2.1): toda decisão mora em `TransferenciaFazendaService` e `DesfazerTransferenciaService`.
 */
class TransferenciaController extends Controller
{
    public function store(Request $request, TransferenciaFazendaService $transferencias)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'fazenda_destino_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'data' => ['required', 'date_format:Y-m-d'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $transferencias->transferir(
            $request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fazenda_destino_id'],
            array_map('intval', $dados['animal_ids']), $dados['chave_idempotencia'], $dados['data'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'transferencia' => $resultado['transferencia'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $transferencia, DesfazerTransferenciaService $desfazedor)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $transferencia, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'transferencia' => $resultado['transferencia'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
