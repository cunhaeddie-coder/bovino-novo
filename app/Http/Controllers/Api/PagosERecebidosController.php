<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\PagosERecebidos;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper — a leitura mora em PagosERecebidos (DAc9). O gerente também lê.
 */
class PagosERecebidosController extends Controller
{
    public function __construct(private readonly PagosERecebidos $pagosERecebidos) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda((int) $dados['fazenda_id'])) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$dados['fazenda_id']}.");
        }

        return response()->json($this->pagosERecebidos->ler((int) $dados['fazenda_id']));
    }
}
