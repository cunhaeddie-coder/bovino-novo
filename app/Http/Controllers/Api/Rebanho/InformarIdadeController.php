<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Rebanho\InformarIdadeService;
use Illuminate\Http\Request;

/** Thin wrapper (DN1): "Informar a idade" de vários. A regra mora no `InformarIdadeService`. */
class InformarIdadeController extends Controller
{
    use RecusaCampoDesconhecido;

    public function store(Request $request, InformarIdadeService $idades)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'animal_ids', 'idade_hoje_meses', 'chave_idempotencia']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'animal_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'animal_ids.*' => ['integer'],
            'idade_hoje_meses' => ['nullable'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $idades->informar(
            $request->user()->id, (int) $dados['fazenda_id'], $dados['animal_ids'], $dados['idade_hoje_meses'] ?? null, $dados['chave_idempotencia'],
        );

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'informacao_id' => $resultado['informacao']->id,
            'quantidade' => $resultado['quantidade'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
