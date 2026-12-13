<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerReclassificacaoService;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\ReclassificacaoFinalidadeService;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.10, LC2.3): a mudança de categoria e a de finalidade, com o dia, e o desfazer de cada uma.
 */
class ReclassificacaoController extends Controller
{
    use RecusaCampoDesconhecido;

    public function categoria(Request $request, ReclassificacaoCategoriaService $servico)
    {
        return $this->registrar($request, 'categoria', fn (array $d, string $dia) => $servico->registrar(
            $request->user()->id, (int) $d['fazenda_id'], array_map('intval', $d['animal_ids']), (string) $d['categoria'], $d['chave_idempotencia'], $dia,
        ));
    }

    public function finalidade(Request $request, ReclassificacaoFinalidadeService $servico)
    {
        return $this->registrar($request, 'finalidade', fn (array $d, string $dia) => $servico->registrar(
            $request->user()->id, (int) $d['fazenda_id'], array_map('intval', $d['animal_ids']), (string) $d['finalidade'], $d['chave_idempotencia'], $dia,
        ));
    }

    public function desfazerCategoria(Request $request, int $reclassificacao, DesfazerReclassificacaoService $desfazedor)
    {
        return $this->desfazer($request, 'reclassificacao_categoria', $reclassificacao, $desfazedor);
    }

    public function desfazerFinalidade(Request $request, int $reclassificacao, DesfazerReclassificacaoService $desfazedor)
    {
        return $this->desfazer($request, 'reclassificacao_finalidade', $reclassificacao, $desfazedor);
    }

    private function registrar(Request $request, string $campo, callable $registrar)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', $campo, 'animal_ids', 'data', 'chave_idempotencia']);
        $dia = $this->diaObrigatorio($request);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            $campo => ['required', 'string'],
            'animal_ids' => ['required', 'array', 'min:1'],
            'animal_ids.*' => ['integer'],
            'chave_idempotencia' => ['required', 'string'],
        ]);

        $resultado = $registrar($dados, $dia);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'reclassificacao' => $resultado['reclassificacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    private function desfazer(Request $request, string $tipo, int $id, DesfazerReclassificacaoService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $tipo, $id, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'reclassificacao' => $resultado['reclassificacao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
