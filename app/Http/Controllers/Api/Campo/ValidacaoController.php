<?php

namespace App\Http\Controllers\Api\Campo;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Models\EnvioCampo;
use App\Services\Campo\ApresentaEnvio;
use App\Services\Campo\LeiturasDoCampo;
use App\Services\Campo\ValidacaoService;
use Illuminate\Http\Request;

/** Thin wrapper (pacote 7, DE16): a lista "A validar" e "Resolvidos", o envio e as ações da validação. Só dono e gerente. */
class ValidacaoController extends Controller
{
    use RecusaCampoDesconhecido;

    public function index(Request $request, LeiturasDoCampo $leituras)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'pilula' => ['nullable', 'string'],
            'pagina' => ['nullable', 'integer'],
        ]);

        return response()->json($leituras->paraValidar($request->user()->id, (int) $dados['fazenda_id'], $dados['pilula'] ?? 'a_validar', (int) ($dados['pagina'] ?? 1)));
    }

    public function show(Request $request, int $envio, LeiturasDoCampo $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($leituras->envio($request->user()->id, (int) $dados['fazenda_id'], $envio));
    }

    public function validar(Request $request, int $envio, ValidacaoService $validacao)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'tirar']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'tirar' => ['nullable', 'array'],
            'tirar.*' => ['integer'],
        ]);

        $r = $validacao->validar($request->user()->id, (int) $dados['fazenda_id'], $envio, $dados['tirar'] ?? []);

        return response()->json(['envio' => ApresentaEnvio::um($r['envio']), 'sessao' => $r['sessao']]);
    }

    public function relato(Request $request, int $envio, ValidacaoService $validacao)
    {
        $dados = $this->soAFazenda($request);

        return $this->resposta($validacao->guardarComoRelato($request->user()->id, $dados, $envio));
    }

    public function juntar(Request $request, int $envio, ValidacaoService $validacao)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'destino_id']);
        $dados = $request->validate(['fazenda_id' => ['required', 'integer'], 'destino_id' => ['nullable']]);

        return $this->resposta($validacao->juntar($request->user()->id, (int) $dados['fazenda_id'], $envio, $dados['destino_id'] ?? null));
    }

    public function descartar(Request $request, int $envio, ValidacaoService $validacao)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'motivo']);
        $dados = $request->validate(['fazenda_id' => ['required', 'integer'], 'motivo' => ['nullable', 'string']]);

        return $this->resposta($validacao->descartar($request->user()->id, (int) $dados['fazenda_id'], $envio, $dados['motivo'] ?? null));
    }

    public function voltar(Request $request, int $envio, ValidacaoService $validacao)
    {
        $dados = $this->soAFazenda($request);

        return $this->resposta($validacao->voltarParaAValidar($request->user()->id, $dados, $envio));
    }

    private function soAFazenda(Request $request): int
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id']);

        return (int) $request->validate(['fazenda_id' => ['required', 'integer']])['fazenda_id'];
    }

    private function resposta(EnvioCampo $envio)
    {
        return response()->json(['envio' => ApresentaEnvio::um($envio)]);
    }
}
