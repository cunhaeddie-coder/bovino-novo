<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Painel\PainelDaFazenda;
use Illuminate\Http\Request;

/** Thin wrapper: toda a leitura mora no PainelDaFazenda (DAp2). */
class PainelController extends Controller
{
    public function __construct(private readonly PainelDaFazenda $painel) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->painel->de($request->user()->id, (int) $dados['fazenda_id']));
    }
}
