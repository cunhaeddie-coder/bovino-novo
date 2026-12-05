<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PiqueteService;
use Illuminate\Http\Request;

/**
 * Cadastro e leitura dos piquetes (DAp5, DAp6). Controller fino: o validate()
 * cobre só o que a tela nunca manda errado (fazenda, chave); toda recusa de
 * regra sai do serviço como DomainException (422 com {mensagem}).
 */
class PiqueteController extends Controller
{
    private const CAMPOS = [
        'nome', 'tamanho', 'tipo_pastagem_id', 'capacidade_media', 'capacidade_aguas', 'capacidade_seca',
        'dias_descanso', 'dias_uso', 'observacao',
    ];

    public function __construct(private readonly PiqueteService $piquetes) {}

    public function index(Request $request)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json($this->piquetes->listar(
            $request->user()->id, (int) $dados['fazenda_id'], $request->query('arquivados') === '1'
        ));
    }

    public function show(Request $request, int $piquete)
    {
        $dados = $request->validate(['fazenda_id' => ['required', 'integer']]);

        return response()->json(['piquete' => $this->piquetes->detalhar($request->user()->id, (int) $dados['fazenda_id'], $piquete)]);
    }

    public function store(Request $request)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $resultado = $this->piquetes->criar(
            $request->user()->id, (int) $dados['fazenda_id'], $request->only(self::CAMPOS), $dados['chave_idempotencia']
        );

        return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
    }

    public function update(Request $request, int $piquete)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->piquetes->atualizar(
            $request->user()->id, (int) $dados['fazenda_id'], $piquete, $request->only(self::CAMPOS), $dados['chave_idempotencia']
        ));
    }

    public function arquivar(Request $request, int $piquete)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->piquetes->arquivar($request->user()->id, (int) $dados['fazenda_id'], $piquete, $dados['chave_idempotencia']));
    }

    public function reativar(Request $request, int $piquete)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->piquetes->reativar($request->user()->id, (int) $dados['fazenda_id'], $piquete, $dados['chave_idempotencia']));
    }

    public function excluir(Request $request, int $piquete)
    {
        $dados = $request->validate($this->regrasDeAcao());

        $this->piquetes->excluir($request->user()->id, (int) $dados['fazenda_id'], $piquete, $dados['chave_idempotencia']);

        return response()->json(['excluido' => true]);
    }

    public function situacao(Request $request, int $piquete)
    {
        $dados = $request->validate($this->regrasDeAcao());

        return response()->json($this->piquetes->situacao(
            $request->user()->id, (int) $dados['fazenda_id'], $piquete,
            $request->input('situacao'), $request->input('data'), $dados['chave_idempotencia']
        ));
    }

    private function regrasDeAcao(): array
    {
        return [
            'fazenda_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'string'],
        ];
    }
}
