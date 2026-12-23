<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\KycService;
use App\Services\TitularService;
use Illuminate\Http\Request;

/** O envio da verificação (VF1, VF2). Controller fino: arruma a entrada e delega; as recusas são do serviço. */
class VerificacaoController extends Controller
{
    public function __construct(private readonly KycService $verificacoes, private readonly TitularService $titulares) {}

    public function store(Request $request, int $titular)
    {
        $usuario = $request->user()->id;
        $resultado = $this->verificacoes->enviar(
            $usuario,
            $titular,
            is_string($request->input('nome')) ? $request->input('nome') : '',
            $request->boolean('declara_uso_do_documento'),
            $request->boolean('declara_regularidade_ibama'),
            is_string($request->input('chave_idempotencia')) ? $request->input('chave_idempotencia') : '',
        );

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado']] + $this->titulares->ler($usuario, $titular));
    }
}
