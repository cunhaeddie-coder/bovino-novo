<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ConfereFornecedorDaRota;
use App\Http\Controllers\Controller;
use App\Models\Arrendamento;
use App\Services\Acesso;
use App\Services\ArrendamentoService;
use Illuminate\Http\Request;

/**
 * Thin wrapper — toda decisão real mora em ArrendamentoService, já provado
 * desde o Vertical 12.
 */
class ArrendamentoController extends Controller
{
    use ConfereFornecedorDaRota;

    public function __construct(private readonly ArrendamentoService $arrendamentos) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        app(Acesso::class)->garantirOperar($request->user()->id, (int) $dados['fazenda_id']);

        $arrendamentos = Arrendamento::where('fazenda_id', $dados['fazenda_id'])
            ->with('parcelas')
            ->orderByDesc('data_inicio')
            ->get();

        return response()->json(['arrendamentos' => $arrendamentos]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'fornecedor_id' => ['required', 'integer'],
            'valor_total' => ['required', 'numeric'],
            'periodicidade' => ['required', 'string', 'in:mensal,anual'],
            'data_inicio' => ['required', 'string'],
            'data_fim' => ['required', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $this->conferirFornecedorDaFazenda($request->user()->id, (int) $dados['fazenda_id'], (int) $dados['fornecedor_id']);

        $resultado = $this->arrendamentos->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['fornecedor_id'],
            (float) $dados['valor_total'],
            $dados['periodicidade'],
            $dados['data_inicio'],
            $dados['data_fim'],
            $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'arrendamento' => $resultado['arrendamento']->load('parcelas'),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function gerarProximaParcela(Request $request, int $arrendamento)
    {
        $resultado = $this->arrendamentos->gerarProximaParcela($request->user()->id, $arrendamento);

        return response()->json(['parcela' => $resultado['parcela']], 201);
    }
}
