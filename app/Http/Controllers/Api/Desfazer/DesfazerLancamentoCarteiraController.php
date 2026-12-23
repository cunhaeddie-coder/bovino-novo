<?php

namespace App\Http\Controllers\Api\Desfazer;

use App\Http\Controllers\Controller;
use App\Services\Carteira\LeituraDaCarteira;
use App\Services\Desfazer\DesfazerLancamentoCarteiraService;
use Illuminate\Http\Request;

/** Thin wrapper (DQ12): o desfazer de um lançamento à mão ou do saldo de abertura. */
class DesfazerLancamentoCarteiraController extends Controller
{
    public function desfazer(Request $request, int $lancamento, DesfazerLancamentoCarteiraService $desfazedor, LeituraDaCarteira $leitura)
    {
        $dados = $request->validate([
            'chave_idempotencia' => ['required', 'string', 'max:80'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $usuario = $request->user()->id;
        $resultado = $desfazedor->desfazer($usuario, $lancamento, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json(
            ['reenvio_detectado' => $resultado['reenvio_detectado'], 'desfazer' => $resultado['desfazer']]
                + $leitura->doLancamento($usuario, $resultado['lancamento']),
            $resultado['reenvio_detectado'] ? 200 : 201,
        );
    }
}
