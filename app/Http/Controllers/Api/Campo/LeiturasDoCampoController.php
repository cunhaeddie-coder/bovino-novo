<?php

namespace App\Http\Controllers\Api\Campo;

use App\Http\Controllers\Controller;
use App\Services\Campo\LeiturasDoCampo;
use Illuminate\Http\Request;

/** Thin wrapper (pacote 7, LVQ10): as leituras da tela de campo. */
class LeiturasDoCampoController extends Controller
{
    public function animais(Request $request, LeiturasDoCampo $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($leituras->animais($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function meusEnvios(Request $request, LeiturasDoCampo $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($leituras->meusEnvios($request->user()->id, (int) $dados['fazenda_id']));
    }
}
