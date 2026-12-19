<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerMorteService;
use App\Services\MorteService;
use App\Services\VoltaAoRebanhoService;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.10, LC2.3): a morte ou o sumiço, o desfazer da morte e a volta do sumido.
 */
class MorteController extends Controller
{
    use RecusaCampoDesconhecido;

    public function store(Request $request, MorteService $mortes)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'tipo', 'causa', 'causa_outra', 'observacao', 'animal_ids', 'data', 'chave_idempotencia', 'envio_id']);
        $tipo = $request->input('tipo');
        if (! in_array($tipo, ['morte', 'sumico'], true)) {
            throw new DomainException('Escolha se o animal morreu ou sumiu.');
        }
        $dia = $this->diaObrigatorio($request);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'causa' => ['required', 'string'],
            'causa_outra' => ['nullable', 'string'],
            'observacao' => ['nullable', 'string'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
            'envio_id' => ['nullable', 'integer'],
        ]);

        $resultado = $mortes->registrar(
            $request->user()->id, (int) $dados['fazenda_id'], array_map('intval', $dados['animal_ids']), $dados['causa'], $dia,
            $dados['chave_idempotencia'], $tipo, $dados['observacao'] ?? null, $dados['causa_outra'] ?? null,
            isset($dados['envio_id']) ? (int) $dados['envio_id'] : null,
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'morte' => $resultado['morte'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $morte, DesfazerMorteService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $morte, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'morte' => $resultado['morte'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function volta(Request $request, int $animal, VoltaAoRebanhoService $voltas)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'data', 'chave_idempotencia']);
        $dia = $this->diaObrigatorio($request);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $voltas->voltar($request->user()->id, (int) $dados['fazenda_id'], $animal, $dia, $dados['chave_idempotencia']);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'volta' => $resultado['volta'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
