<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Insumo;
use App\Models\Usuario;
use App\Services\EstoqueDoInsumo;
use App\Services\InsumoCadastroService;
use DomainException;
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

        $usuario = Usuario::findOrFail($request->user()->id);
        if (! $usuario->temRelacaoComFazenda((int) $dados['fazenda_id'])) {
            throw new DomainException("Operação recusada: usuário sem relação com a Fazenda {$dados['fazenda_id']}.");
        }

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
}
