<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConsumoInsumo;
use App\Models\Insumo;
use App\Services\ConsumoInsumoService;
use App\Services\Desfazer\DesfazerConsumoService;
use App\Support\HojeDaFazenda;
use Illuminate\Http\Request;

/**
 * Thin wrapper (LP29): usar do estoque sem passar pela Saúde e desfazer o uso. Toda regra mora em `ConsumoInsumoService` e
 * `Desfazer\DesfazerConsumoService`.
 */
class UsoDeInsumoController extends Controller
{
    public function __construct(
        private readonly ConsumoInsumoService $consumos,
        private readonly DesfazerConsumoService $desfazedor,
    ) {}

    public function store(Request $request, int $insumo)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'data' => ['required', 'string'],
            'quantidade' => ['required', 'numeric'],
            'unidade' => ['nullable', 'string'],
            'finalidade' => ['nullable', 'string'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $this->consumos->usar(
            $request->user()->id, (int) $dados['fazenda_id'], $insumo, (float) $dados['quantidade'], $dados['data'],
            $dados['unidade'] ?? null, $dados['finalidade'] ?? null, $dados['chave_idempotencia']
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'consumo' => $this->consumo($resultado['consumo']),
            // O saldo de agora, lido depois do commit (também no reenvio).
            'insumo' => Insumo::findOrFail($resultado['consumo']->insumo_id),
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $consumo)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string'],
        ]);

        $resultado = $this->desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $consumo, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'consumo' => $this->consumo($resultado['consumo']),
            'desfeito' => [
                'em' => HojeDaFazenda::de((int) $dados['fazenda_id'])->diaDe($resultado['desfazer']->created_at),
                'por' => $resultado['desfazer']->usuario?->nome,
            ],
            'insumo' => $resultado['insumo'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    /** @return array<string, mixed> */
    private function consumo(ConsumoInsumo $consumo): array
    {
        return [
            'id' => $consumo->id,
            'insumo_id' => $consumo->insumo_id,
            'quantidade' => $consumo->quantidade,
            'data_consumo' => $consumo->data_consumo,
            'finalidade' => $consumo->finalidade,
        ];
    }
}
