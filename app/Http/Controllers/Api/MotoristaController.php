<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LeiturasDoFrete;
use App\Services\MotoristaService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — o cadastro "Sou motorista" e a situação dele (DE15). O cadastro e a situação pedem só o login: quem ainda não foi
 * aprovado precisa vê-los. A decisão real mora em MotoristaService (a aprovação é pela equipe Bovino, nos comandos da agência).
 */
class MotoristaController extends Controller
{
    public function __construct(private readonly MotoristaService $motoristas, private readonly LeiturasDoFrete $leituras) {}

    public function show(Request $request)
    {
        return response()->json(['motorista' => $this->leituras->cadastro($request->user()->id)]);
    }

    public function cadastrar(Request $request)
    {
        $dados = $request->validate([
            'documento' => ['required', 'string', 'max:20'],
            'cnh' => ['required', 'string', 'max:20'],
            'placa' => ['required', 'string', 'max:10'],
            'telefone' => ['required', 'string', 'max:20'],
            'cidade' => ['required', 'string', 'max:80'],
            'uf' => ['required', 'string', 'size:2'],
        ]);

        $this->motoristas->cadastrar($request->user()->id, $dados);

        return response()->json(['motorista' => $this->leituras->cadastro($request->user()->id)], 201);
    }
}
