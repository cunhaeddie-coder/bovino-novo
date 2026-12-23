<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\DesmamaService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.10, LC2.3): a desmama, "Usar o valor das Configurações" (sem `data`) e o desfazer.
 */
class DesmamaController extends Controller
{
    use RecusaCampoDesconhecido;

    public function store(Request $request, DesmamaService $desmamas)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'animal_ids', 'data', 'chave_idempotencia', 'motivo', 'confirma_desmama_cedo']);
        $dia = $this->diaObrigatorio($request);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string'],
            'confirma_desmama_cedo' => ['nullable', 'boolean'],
        ]);

        $resultado = $desmamas->registrar(
            $request->user()->id, (int) $dados['fazenda_id'], array_map('intval', $dados['animal_ids']), $dia, $dados['chave_idempotencia'],
            $dados['motivo'] ?? null, (bool) ($dados['confirma_desmama_cedo'] ?? false),
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desmama' => $resultado['desmama'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function usarValor(Request $request, DesmamaService $desmamas)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'animal_ids', 'chave_idempotencia']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $desmamas->usarValorDasConfiguracoes($request->user()->id, (int) $dados['fazenda_id'], array_map('intval', $dados['animal_ids']), $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'historico' => $resultado['historico'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $desmama, DesfazerDesmamaService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $desmama, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'desmama' => $resultado['desmama'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
