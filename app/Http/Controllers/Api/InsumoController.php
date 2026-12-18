<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Insumo;
use App\Services\Acesso;
use App\Services\EstoqueDoInsumo;
use App\Services\InsumoCadastroService;
use Illuminate\Http\Request;

/**
 * Leitura de apoio pra tela de Compra de Insumo (seleção de "insumo
 * existente" vs. declarar "insumo novo") — isolamento por Fazenda. Desde os
 * acertos da etapa 2 (DAc3): também o estoque de um insumo e a unidade.
 */
class InsumoController extends Controller
{
    public function __construct(
        private readonly EstoqueDoInsumo $estoque,
        private readonly InsumoCadastroService $cadastro,
    ) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
        ]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $insumos = Insumo::where('fazenda_id', $dados['fazenda_id'])->orderBy('nome')->get();

        return response()->json(['insumos' => $insumos]);
    }

    // DAc3: o estoque de um insumo, com as entradas e as saídas.
    public function show(Request $request, int $insumo)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->estoque->ler($request->user()->id, (int) $dados['fazenda_id'], $insumo));
    }

    // DAc3: informar a unidade de um insumo antigo (uma vez só).
    public function informarUnidade(Request $request, int $insumo)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'unidade' => ['required', 'string'],
        ]);

        $resultado = $this->cadastro->informarUnidade($request->user()->id, (int) $dados['fazenda_id'], $insumo, $dados['unidade']);

        return response()->json(['insumo' => $resultado['insumo']]);
    }

    // LP21: o Editar do insumo (a unidade, o nome, o plural e quanto vem em cada embalagem). Só os campos enviados mudam.
    public function editar(Request $request, int $insumo)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'unidade' => ['nullable', 'string'],
            'embalagem' => ['nullable', 'string'],
            'embalagem_plural' => ['nullable', 'string'],
            'quantidade_por_embalagem' => ['nullable', 'numeric'],
        ]);

        $resultado = $this->cadastro->editar(
            $request->user()->id, (int) $dados['fazenda_id'], $insumo,
            $request->only(InsumoCadastroService::CAMPOS), $dados['chave_idempotencia']
        );

        return response()->json(['insumo' => $resultado['insumo'], 'reenvio_detectado' => $resultado['reenvio_detectado'], 'alterado' => $resultado['alterado']]);
    }
}
