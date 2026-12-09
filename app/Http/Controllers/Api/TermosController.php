<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TermosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Termos (DA8). Controller fino: a regra e o efeito moram no `TermosService`. */
class TermosController extends Controller
{
    public function __construct(private readonly TermosService $termos) {}

    public function show(): JsonResponse
    {
        return response()->json($this->termos->ler());
    }

    public function aceitar(Request $request): JsonResponse
    {
        $versao = $request->input('versao');
        $aceite = $this->termos->aceitar($request->user(), is_string($versao) ? $versao : null);

        return response()->json(['versao' => $aceite->versao, 'aceito_em' => $aceite->aceito_em->toIso8601String()]);
    }
}
