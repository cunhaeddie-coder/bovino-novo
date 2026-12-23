<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfiguracaoFiscalService;
use Illuminate\Http\Request;

/** A taxa da venda (IM1, DQ10). Toda decisão mora em ConfiguracaoFiscalService. */
class ConfiguracaoFiscalController extends Controller
{
    public function __construct(private readonly ConfiguracaoFiscalService $fiscal) {}

    public function show(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->fiscal->ler($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'taxa' => ['required', 'numeric'],
            'vale_a_partir_de' => ['required', 'string'],
            'quem_paga_padrao' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->fiscal->definirTaxa(
            $request->user()->id,
            (int) $dados['fazenda_id'],
            (float) $dados['taxa'],
            $dados['vale_a_partir_de'],
            $dados['quem_paga_padrao'],
            $dados['chave_idempotencia']
        );

        return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
