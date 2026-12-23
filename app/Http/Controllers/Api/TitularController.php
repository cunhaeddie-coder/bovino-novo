<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TitularService;
use Illuminate\Http\Request;

/** A tela do titular (TIT1, TIT2): a leitura e o "Corrigir o documento". Controller fino: valida a entrada e delega ao serviço. */
class TitularController extends Controller
{
    public function __construct(private readonly TitularService $titulares) {}

    public function show(Request $request, int $titular)
    {
        return response()->json($this->titulares->ler($request->user()->id, $titular));
    }

    public function corrigir(Request $request, int $titular)
    {
        $dados = $request->validate([
            'documento' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'documento.*' => TitularService::DOCUMENTO_INVALIDO,
            'chave_idempotencia.*' => 'Pedido inválido. Recarregue a página e tente de novo.',
        ]);

        $usuario = $request->user()->id;
        $resultado = $this->titulares->corrigir($usuario, $titular, $dados['documento'], $dados['chave_idempotencia']);

        return response()->json($resultado + $this->titulares->ler($usuario, $titular));
    }
}
