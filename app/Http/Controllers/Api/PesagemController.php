<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecusaCampoDesconhecido;
use App\Http\Controllers\Controller;
use App\Services\Desfazer\DesfazerPesagemService;
use App\Services\LeiturasDaPesagem;
use App\Services\PesagemService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Thin wrapper (E4-A4.04, LP2, LP3, LP6, LP10): toda decisão mora em `PesagemService`, `DesfazerPesagemService` e `LeiturasDaPesagem`.
 * Campo que a rota não conhece é recusado com 422, e o campo do outro modo também (o curral não tem `quantidade`; a média não tem `pesagens`).
 */
class PesagemController extends Controller
{
    use RecusaCampoDesconhecido;

    public function index(Request $request, LeiturasDaPesagem $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer'], 'pagina' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($leituras->lista($request->user()->id, (int) $dados['fazenda_id'], isset($dados['pagina']) ? (int) $dados['pagina'] : null));
    }

    public function animais(Request $request, LeiturasDaPesagem $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($leituras->animais($request->user()->id, (int) $dados['fazenda_id']));
    }

    public function show(Request $request, int $sessao, LeiturasDaPesagem $leituras)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($leituras->sessao($request->user()->id, (int) $dados['fazenda_id'], $sessao));
    }

    public function store(Request $request, PesagemService $pesagens)
    {
        $modo = $request->input('modo');
        if (! in_array($modo, ['curral', 'media'], true)) {
            throw ValidationException::withMessages(['modo' => 'Escolha como pesar: animal por animal ou pela média.']);
        }
        $this->recusarCampoDesconhecido($request, array_merge(
            ['fazenda_id', 'modo', 'lote_id', 'data', 'chave_idempotencia'],
            $modo === 'curral' ? ['pesagens', 'terminado_em'] : ['peso_total', 'quantidade'],
        ));
        $dia = $this->diaObrigatorio($request);

        $regras = [
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ];
        if ($modo === 'curral') {
            // Sem `min:1`: a pesagem vazia tem a frase do serviço ("Pese ao menos um animal antes de terminar.").
            $regras += [
                'lote_id' => ['nullable', 'integer'],
                'terminado_em' => ['nullable', 'string'],
                'pesagens' => ['nullable', 'array'],
                'pesagens.*' => ['array'],
                'pesagens.*.animal_id' => ['required', 'integer'],
                'pesagens.*.peso' => ['required', 'numeric'],
            ];
        } else {
            $regras += [
                'lote_id' => ['required', 'integer'],
                'peso_total' => ['required', 'numeric'],
                'quantidade' => ['required', 'integer'],
            ];
        }
        $dados = $request->validate($regras);
        if ($modo === 'curral') {
            $this->recusarChaveDesconhecida($dados['pesagens'] ?? [], ['animal_id', 'peso'], 'pesagens');
        }

        $corpo = ['modo' => $modo, 'lote_id' => $dados['lote_id'] ?? null, 'data' => $dia, 'chave_idempotencia' => $dados['chave_idempotencia']]
            + ($modo === 'curral' ? ['pesagens' => $dados['pesagens'] ?? [], 'terminado_em' => $dados['terminado_em'] ?? null] : ['peso_total' => $dados['peso_total'], 'quantidade' => $dados['quantidade']]);

        $resultado = $pesagens->registrarSessao($request->user()->id, (int) $dados['fazenda_id'], $corpo);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'sessao' => $resultado['sessao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function desfazer(Request $request, int $sessao, DesfazerPesagemService $desfazedor)
    {
        $this->recusarCampoDesconhecido($request, ['fazenda_id', 'chave_idempotencia', 'motivo']);
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $resultado = $desfazedor->desfazer($request->user()->id, (int) $dados['fazenda_id'], $sessao, $dados['chave_idempotencia'], $dados['motivo'] ?? null);

        return response()->json([
            'reenvio_detectado' => $resultado['reenvio_detectado'],
            'desfazer' => $resultado['desfazer'],
            'sessao' => $resultado['sessao'],
        ], $resultado['reenvio_detectado'] ? 200 : 201);
    }
}
