<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Avisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** O sino (AVI1). Tudo é da própria conta: nenhuma rota recebe fazenda nem pessoa. */
class AvisoController extends Controller
{
    public function __construct(private readonly Avisos $avisos) {}

    public function index(Request $request): JsonResponse
    {
        $antesDe = $request->integer('antes_de');

        return response()->json($this->avisos->lista($request->user()->id, $antesDe > 0 ? $antesDe : null));
    }

    public function marcarTodos(Request $request): JsonResponse
    {
        $this->avisos->marcarTodosVistos($request->user()->id);

        return response()->json(['nao_vistos' => $this->avisos->naoVistos($request->user()->id)]);
    }

    public function visto(Request $request, int $aviso): JsonResponse
    {
        // O de outra pessoa e o que não existe recebem a mesma resposta, sem texto.
        abort_unless($this->avisos->marcarVisto($request->user()->id, $aviso), 404);

        return response()->json(['nao_vistos' => $this->avisos->naoVistos($request->user()->id)]);
    }
}
