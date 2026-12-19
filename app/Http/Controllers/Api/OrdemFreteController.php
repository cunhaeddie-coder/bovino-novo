<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrdemFrete;
use App\Services\Acesso;
use App\Services\LeiturasDoFrete;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em OrdemFreteService/PropostaFreteService, e a leitura em
 * LeiturasDoFrete (E4-A6). O lado da fazenda: pedir o frete, ver os lances, contratar, cancelar e concluir. O lance e o cadastro
 * são do motorista (`LancesDoMotoristaController`, `MotoristaController`).
 */
class OrdemFreteController extends Controller
{
    public function __construct(
        private readonly OrdemFreteService $ordens,
        private readonly PropostaFreteService $propostas,
        private readonly LeiturasDoFrete $leituras,
    ) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        return response()->json(['ordens_frete' => $this->leituras->daFazenda((int) $dados['fazenda_id'])]);
    }

    public function show(Request $request, int $ordemFrete)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);
        $fazendaId = (int) $dados['fazenda_id'];

        app(Acesso::class)->garantirOperar($request->user()->id, $fazendaId);
        $ordem = OrdemFrete::where('id', $ordemFrete)->where('fazenda_id', $fazendaId)->first();
        if ($ordem === null) {
            throw new DomainException('Pedido não encontrado.');
        }

        return response()->json(['ordem_frete' => $this->leituras->daFazenda($fazendaId, $ordem->newCollection([$ordem]))[0]]);
    }

    public function solicitar(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'origem_cidade' => ['required', 'string', 'max:80'],
            'origem_uf' => ['required', 'string', 'size:2'],
            'destino_cidade' => ['required', 'string', 'max:80'],
            'destino_uf' => ['required', 'string', 'size:2'],
            'destino_nome' => ['nullable', 'string', 'max:80'],
            'cabecas' => ['required', 'integer', 'min:1', 'max:65535'],
            'sexo' => ['nullable', 'string', 'in:macho,femea'],
            'categoria' => ['nullable', 'string', 'in:bezerro,jovem,adulto,reprodutor'],
            'data_desejada' => ['required', 'date_format:Y-m-d'],
            'embarque' => ['required', 'string', 'max:200'],
            'telefone_contato' => ['required', 'string', 'max:20'],
            'observacao' => ['nullable', 'string', 'max:300'],
        ]);

        $resultado = $this->ordens->solicitar($request->user()->id, (int) $dados['fazenda_id'], $dados['chave_idempotencia'], $dados);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'ordem_frete' => $this->leituras->umaDaFazenda($resultado['ordem_frete']),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function aceitarProposta(Request $request, int $ordemFrete)
    {
        $dados = $request->validate([
            'proposta_id' => ['required', 'integer'],
            'vencimento' => ['required', 'date_format:Y-m-d'],
        ]);

        $resultado = $this->propostas->aceitarProposta($request->user()->id, $ordemFrete, $dados['proposta_id'], $dados['vencimento']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'ordem_frete' => $this->leituras->umaDaFazenda($resultado['ordem_frete']),
            'proposta' => ['id' => $resultado['proposta']->id, 'valor' => $resultado['proposta']->valor_proposto, 'status' => $resultado['proposta']->status],
        ]);
    }

    public function cancelar(Request $request, int $ordemFrete)
    {
        $resultado = $this->ordens->cancelar($request->user()->id, $ordemFrete);

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado'], 'ordem_frete' => $this->leituras->umaDaFazenda($resultado['ordem_frete'])]);
    }

    public function concluir(Request $request, int $ordemFrete)
    {
        $dados = $request->validate(['data' => ['nullable', 'date_format:Y-m-d']]);

        $resultado = $this->ordens->concluir($request->user()->id, $ordemFrete, $dados['data'] ?? null);

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado'], 'ordem_frete' => $this->leituras->umaDaFazenda($resultado['ordem_frete'])]);
    }
}
