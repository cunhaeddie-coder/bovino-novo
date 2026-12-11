<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EquipeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A equipe da fazenda (DA14, item 5). Controller fino: o `EquipeService` confere o acesso e guarda toda a regra. */
class EquipeController extends Controller
{
    public function __construct(private readonly EquipeService $equipe) {}

    public function index(Request $request, int $fazenda): JsonResponse
    {
        return response()->json($this->equipe->listar($request->user()->id, $fazenda));
    }

    public function tirar(Request $request, int $fazenda, int $papel): JsonResponse
    {
        $this->equipe->tirar($request->user()->id, $fazenda, $papel);

        return response()->json(['sucesso' => true]);
    }

    public function tornarDono(Request $request, int $fazenda, int $papel): JsonResponse
    {
        $this->equipe->tornarDono($request->user()->id, $fazenda, $papel);

        return response()->json(['sucesso' => true]);
    }

    public function sair(Request $request, int $fazenda): JsonResponse
    {
        $this->equipe->sair($request->user()->id, $fazenda);

        return response()->json(['sucesso' => true]);
    }
}
