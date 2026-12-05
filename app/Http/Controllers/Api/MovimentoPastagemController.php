<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Pastagem\AvisosDaPastagem;
use App\Services\Pastagem\MovimentoPastagemService;
use Illuminate\Http\Request;

/**
 * O movimento da pastagem (DAp7). Controller fino: o validate() cobre só a
 * fazenda e a chave; toda recusa de regra sai do serviço como DomainException
 * (422 com {mensagem}).
 */
class MovimentoPastagemController extends Controller
{
    private const CORPO = ['data', 'chave_idempotencia', 'selecao', 'destinos', 'reabrir'];

    public function __construct(private readonly MovimentoPastagemService $movimentos, private readonly AvisosDaPastagem $avisos) {}

    public function index(Request $request)
    {
        $dados = $request->validate([
            'fazenda_id' => ['required', 'integer'],
            'piquete_id' => ['nullable', 'integer'],
            'lote_id' => ['nullable', 'integer'],
            'animal_id' => ['nullable', 'integer'],
        ]);

        return response()->json($this->movimentos->listar(
            $request->user()->id, (int) $dados['fazenda_id'],
            isset($dados['piquete_id']) ? (int) $dados['piquete_id'] : null,
            isset($dados['lote_id']) ? (int) $dados['lote_id'] : null,
            isset($dados['animal_id']) ? (int) $dados['animal_id'] : null,
        ));
    }

    public function avisos(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json(['avisos' => $this->avisos->de($request->user()->id, (int) $dados['fazenda_id'])]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer'], 'chave_idempotencia' => ['required', 'string']]);

        $resultado = $this->movimentos->mover($request->user()->id, (int) $dados['fazenda_id'], $request->only(self::CORPO));

        return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function previa(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->movimentos->previa($request->user()->id, (int) $dados['fazenda_id'], $request->only(self::CORPO)));
    }

    public function desfazer(Request $request, int $movimento)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer'], 'chave_idempotencia' => ['required', 'string']]);

        return response()->json($this->movimentos->desfazer($request->user()->id, (int) $dados['fazenda_id'], $movimento, $dados['chave_idempotencia']));
    }
}
