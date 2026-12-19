<?php

namespace App\Http\Controllers\Api\Rebanho;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\NascimentoService;
use DomainException;
use Illuminate\Http\Request;

/**
 * Thin wrapper (E4-A2.10, LC2.3): toda decisão mora em `NascimentoService` e `DesfazerNascimentoService`.
 * `modo` é `um_a_um` (`filhotes[]`) ou `varios` (`machos`, `femeas`, `raca`, `piquete_id`).
 */
class NascimentoController extends Controller
{
    use RecusaCampoDesconhecido;

    private const FILHOTE = ['mae_id', 'sexo', 'raca', 'peso_nascimento', 'nome', 'identificacao', 'nasceu_morto'];

    public function store(Request $request, NascimentoService $nascimentos)
    {
        $modo = $request->input('modo');
        if (! in_array($modo, ['um_a_um', 'varios'], true)) {
            throw new DomainException('Escolha se os bezerros foram lançados um a um ou vários de uma vez.');
        }
        $comum = ['fazenda_id', 'modo', 'data', 'chave_idempotencia'];
        $this->recusarCampoDesconhecido($request, $modo === 'um_a_um' ? [...$comum, 'filhotes', 'confirma_intervalo_com', 'prematuro', 'envio_id'] : [...$comum, 'machos', 'femeas', 'raca', 'piquete_id']);
        $dia = $this->diaObrigatorio($request);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'confirma_intervalo_com' => ['nullable', 'date_format:Y-m-d'],
            'prematuro' => ['nullable', 'boolean'],
            'envio_id' => ['nullable', 'integer'],
            'filhotes' => ['array'],
            'filhotes.*' => ['array'],
            'machos' => ['integer'],
            'femeas' => ['integer'],
            'raca' => ['nullable', 'string'],
            'piquete_id' => ['nullable', 'integer'],
        ]);
        $usuarioId = $request->user()->id;
        $fazendaId = (int) $dados['fazenda_id'];

        if ($modo === 'um_a_um') {
            $this->recusarChaveDesconhecida($dados['filhotes'] ?? [], self::FILHOTE, 'filhotes');
            $resultado = $nascimentos->registrar($usuarioId, $fazendaId, $dados['filhotes'] ?? [], $dia, $dados['chave_idempotencia'],
                $dados['confirma_intervalo_com'] ?? null, (bool) ($dados['prematuro'] ?? false), isset($dados['envio_id']) ? (int) $dados['envio_id'] : null);
        } else {
            $resultado = $nascimentos->registrarVarios(
                $usuarioId, $fazendaId, $dia, (int) ($dados['machos'] ?? 0), (int) ($dados['femeas'] ?? 0),
                $dados['raca'] ?? null, isset($dados['piquete_id']) ? (int) $dados['piquete_id'] : null, $dados['chave_idempotencia'],
            );
        }

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'nascimento' => $resultado['nascimento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $nascimento, DesfazerNascimentoService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $nascimento, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'nascimento' => $resultado['nascimento'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
