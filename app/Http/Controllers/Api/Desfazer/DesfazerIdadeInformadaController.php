<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerIdadeInformadaService;
use Illuminate\Http\Request;

/** Thin wrapper (FT5): o desfazer de um "Informar a idade". */
class DesfazerIdadeInformadaController extends Controller
{
    use RecusaCampoDesconhecido;

    public function desfazer(Request $request, int $informacao, DesfazerIdadeInformadaService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $informacao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
