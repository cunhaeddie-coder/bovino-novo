<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerCancelamentoGtaService;
use App\Services\Desfazer\DesfazerConclusaoGtaService;
use App\Services\GtaService;
use App\Services\LeiturasDaSeparacaoEGta;
use App\Support\DiaDoNegocio;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em GtaService, já provado
 * (schema+domínio+concorrência real) desde o Vertical 6. Pacote 5 (E4-A5.05): o concluir com o dia, o cancelar, os dois desfazeres e
 * as leituras.
 */
class GtaController extends Controller
{
    public function __construct(
        private readonly GtaService $gtas,
        private readonly LeiturasDaSeparacaoEGta $leituras,
    ) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->leituras->gtas($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function show(Request $request, int $gta)
    {
        return response()->json($this->leituras->gta($request->user()->id, $gta));
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'destino' => ['required', 'string'],
            'valor_bruto' => ['required', 'numeric'],
            'data_emissao' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'separacao_venda_id' => ['nullable', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->gtas->registrar(
            $request->user()->id,
            $dados['fazenda_id'],
            $dados['animal_ids'],
            $dados['destino'],
            count($dados['animal_ids']),
            (float) $dados['valor_bruto'],
            DiaDoNegocio::ler($dados['data_emissao']).' 00:00:00',
            $dados['chave_idempotencia'],
            isset($dados['separacao_venda_id']) ? (int) $dados['separacao_venda_id'] : null,
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'gta' => $resultado['gta'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function concluir(Request $request, int $gta)
    {
        $dados = $request->validate([
            'data' => ['nullable', 'date_format:Y-m-d'],
            'chave_idempotencia' => ['nullable', 'string'],
        ]);

        $resultado = $this->gtas->concluir($request->user()->id, $gta, $dados['data'] ?? null, $dados['chave_idempotencia'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'gta' => $resultado['gta'],
        ]);
    }

    public function cancelar(Request $request, int $gta)
    {
        $dados = $request->validate([
            'motivo' => ['required', 'string', 'max:120'],
            'chave_idempotencia' => ['required', 'string'],
        ], [
            'motivo.required' => 'Escreva o motivo do cancelamento.',
            'motivo.max' => 'O motivo pode ter no máximo 120 letras.',
        ]);

        $resultado = $this->gtas->cancelar($request->user()->id, $gta, $dados['motivo'], $dados['chave_idempotencia']);

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado'], 'gta' => $resultado['gta']], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazerConclusao(Request $request, int $gta)
    {
        $dados = $request->validate(['chave_idempotencia' => ['required', 'string'], 'motivo' => ['nullable', 'string', 'max:500']]);

        $resultado = app(DesfazerConclusaoGtaService::class)->desfazer($request->user()->id, $gta, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'], 'desfazer' => $resultado['desfazer'], 'gta' => $resultado['gta'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazerCancelamento(Request $request, int $gta)
    {
        $dados = $request->validate(['chave_idempotencia' => ['required', 'string'], 'motivo' => ['nullable', 'string', 'max:500']]);

        $resultado = app(DesfazerCancelamentoGtaService::class)->desfazer($request->user()->id, $gta, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'], 'desfazer' => $resultado['desfazer'], 'gta' => $resultado['gta'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
