<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LeiturasDoFrete;
use App\Services\PropostaFreteService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — o lado do motorista aprovado (DE15, `MotoristaAprovado` na rota): os fretes abertos, o lance, o retirar, os lances e o
 * frete contratado. Nenhuma regra de domínio aqui: ela mora em PropostaFreteService e a leitura em LeiturasDoFrete.
 */
class LancesDoMotoristaController extends Controller
{
    public function __construct(private readonly PropostaFreteService $propostas, private readonly LeiturasDoFrete $leituras) {}

    public function fretesAbertos(Request $request)
    {
        return response()->json(['fretes_abertos' => $this->leituras->fretesAbertos($request->user()->id)]);
    }

    public function lances(Request $request)
    {
        return response()->json(['lances' => $this->leituras->lances($request->user()->id)]);
    }

    public function frete(Request $request, int $ordemFrete)
    {
        return response()->json(['frete' => $this->leituras->frete($request->user()->id, $ordemFrete)]);
    }

    public function darLance(Request $request, int $ordemFrete)
    {
        $dados = $request->validate([
            'valor' => ['required', 'numeric'],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ]);

        $resultado = $this->propostas->darLance($request->user()->id, $ordemFrete, (float) $dados['valor'], $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'lance' => ['id' => $resultado['proposta']->id, 'valor' => $resultado['proposta']->valor_proposto, 'situacao' => 'pendente'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function retirar(Request $request, int $proposta)
    {
        $resultado = $this->propostas->retirar($request->user()->id, $proposta);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'lance' => ['id' => $resultado['proposta']->id, 'valor' => $resultado['proposta']->valor_proposto, 'situacao' => 'retirado'],
        ]);
    }
}
