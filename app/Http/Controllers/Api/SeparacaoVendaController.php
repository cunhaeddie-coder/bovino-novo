<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerCancelamentoSeparacaoService;
use App\Services\LeiturasDaSeparacaoEGta;
use App\Services\SeparacaoVendaService;
use App\Support\DiaDoNegocio;
use Illuminate\Http\Request;

/**
 * Thin wrapper — nenhuma regra de domínio aqui. Toda decisão real mora em SeparacaoVendaService (E4-A5.03 a E4-A5.05, DE18).
 */
class SeparacaoVendaController extends Controller
{
    public function __construct(
        private readonly SeparacaoVendaService $separacoes,
        private readonly LeiturasDaSeparacaoEGta $leituras,
    ) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->leituras->separacoes($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function show(Request $request, int $separacao)
    {
        return response()->json($this->leituras->separacao($request->user()->id, $separacao));
    }

    public function store(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'valor_total' => ['required', 'numeric'],
            'data' => ['required', 'date_format:Y-m-d,Y-m-d H:i:s'],
            'comprador' => ['nullable', 'string', 'max:80'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->separacoes->registrar(
            $request->user()->id,
            (int) $dados['fazenda_id'],
            $dados['animal_ids'],
            (float) $dados['valor_total'],
            DiaDoNegocio::ler($dados['data']).' 00:00:00',
            $dados['chave_idempotencia'],
            $dados['comprador'] ?? null,
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'separacao' => $resultado['separacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function concluir(Request $request, int $separacao)
    {
        $dados = $request->validate([
            'data' => ['required', 'date_format:Y-m-d'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'valor_final' => ['required', 'numeric'],
            'chave_idempotencia' => ['required', 'string'],
        ], [
            'animal_ids.required' => 'Marque ao menos um animal que saiu.',
            'animal_ids.min' => 'Marque ao menos um animal que saiu.',
        ]);

        $resultado = $this->separacoes->concluir(
            $request->user()->id, $separacao, $dados['data'], $dados['animal_ids'], (float) $dados['valor_final'], $dados['chave_idempotencia'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'separacao' => $resultado['separacao'],
        ]);
    }

    public function cancelar(Request $request, int $separacao)
    {
        $dados = $request->validate([
            'motivo' => ['required', 'string', 'max:120'],
            'chave_idempotencia' => ['required', 'string'],
        ], [
            'motivo.required' => 'Escreva o motivo do cancelamento.',
            'motivo.max' => 'O motivo pode ter no máximo 120 letras.',
        ]);

        $resultado = $this->separacoes->cancelar($request->user()->id, $separacao, $dados['motivo'], $dados['chave_idempotencia']);

        return response()->json(['reenvio_detectado' => $resultado['reenvio_detectado'], 'separacao' => $resultado['separacao']], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazerCancelamento(Request $request, int $separacao)
    {
        $dados = $request->validate(['chave_idempotencia' => ['required', 'string'], 'motivo' => ['nullable', 'string', 'max:500']]);

        $resultado = app(DesfazerCancelamentoSeparacaoService::class)->desfazer($request->user()->id, $separacao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'], 'desfazer' => $resultado['desfazer'], 'separacao' => $resultado['separacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
