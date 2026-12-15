<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Arrendamento\EncerramentoArrendamentoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em EncerramentoArrendamentoService (E4-A3.07).
 */
class EncerramentoArrendamentoController extends Controller
{
    public function __construct(private readonly EncerramentoArrendamentoService $encerramentos) {}

    public function encerrar(Request $request, int $arrendamento)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            // PA6 (LC22): o dia, com ou sem hora; a API grava o dia (molde do FuncionarioController).
            'data' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'como_terminou' => ['required', 'string', 'in:acordo,retomada,outro'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->encerramentos->encerrar(
            $request->user()->id, (int) $dados['fazenda_id'], $arrendamento, $dados['data'], $dados['como_terminou'], $dados['observacao'] ?? null, $dados['chave_idempotencia'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'encerramento' => $resultado['encerramento'],
            'arrendamento' => $resultado['arrendamento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
