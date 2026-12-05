<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LoteService;
use Illuminate\Http\Request;

/**
 * Lote da fazenda (E4, DA10/DA12): agrupa animais e nada mais. Quantidade,
 * soma e média são lidas dos animais ativos, nunca de coluna do lote. A regra
 * mora no LoteService; aqui só valida o formato e responde. Lote de outra
 * fazenda recebe "não encontrado" (INV-029).
 */
class LoteController extends Controller
{
    public function __construct(private readonly LoteService $lotes) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'incluir_desfeitos' => ['nullable'],
        ]);

        return response()->json([
            'lotes' => $this->lotes->listar($request->user()->id, (int) $dados['fazenda_id'], $request->boolean('incluir_desfeitos')),
        ]);
    }

    public function show(Request $request, int $lote)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json(['lote' => $this->lotes->ler($request->user()->id, (int) $dados['fazenda_id'], $lote)]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'nome' => ['required', 'string', 'max:80'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $r = $this->lotes->criar($request->user()->id, (int) $dados['fazenda_id'], $dados['nome'], $dados['animal_ids'], $dados['chave_idempotencia']);

        return response()->json($this->resposta($r), $r['reenvio_detectado'] ? 200 : 201);
    }

    public function colocar(Request $request, int $lote)
    {
        $dados = $this->validarAcao($request);
        $dados += $request->validate(['levar_para_piquete_id' => ['nullable', 'integer']]);
        $r = $this->lotes->colocar($request->user()->id, (int) $dados['fazenda_id'], $lote, $dados['animal_ids'], $dados['chave_idempotencia'], isset($dados['levar_para_piquete_id']) ? (int) $dados['levar_para_piquete_id'] : null);

        return response()->json($this->resposta($r));
    }

    public function tirar(Request $request, int $lote)
    {
        $dados = $this->validarAcao($request);
        $r = $this->lotes->tirar($request->user()->id, (int) $dados['fazenda_id'], $lote, $dados['animal_ids'], $dados['chave_idempotencia']);

        return response()->json($this->resposta($r));
    }

    public function desfazer(Request $request, int $lote)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);
        $r = $this->lotes->desfazer($request->user()->id, (int) $dados['fazenda_id'], $lote, $dados['chave_idempotencia']);

        return response()->json($this->resposta($r));
    }

    private function validarAcao(Request $request): array
    {
        return $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);
    }

    private function resposta(array $resultado): array
    {
        return ['reenvio_detectado' => $resultado['reenvio_detectado'], 'lote' => $this->lotes->resumoDe($resultado['lote'])];
    }
}
