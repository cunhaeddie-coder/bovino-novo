<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfirmacaoDeEmailService;
use App\Services\MinhaContaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Minha conta (DA6). Controller fino: todas as rotas são sobre a PRÓPRIA conta (`$request->user()`), nenhuma recebe
 * id de pessoa, e um `usuario_id` no corpo nunca é lido. Toda regra e todo efeito moram nos serviços.
 */
class MinhaContaController extends Controller
{
    public function __construct(
        private readonly MinhaContaService $conta,
        private readonly ConfirmacaoDeEmailService $confirmacao,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->conta->ler($request->user(), $this->sessaoAtual($request)));
    }

    public function nome(Request $request): JsonResponse
    {
        $conta = $this->conta->trocarNome($request->user(), $this->texto($request, 'nome'));

        return response()->json(['usuario' => ['id' => $conta->id, 'nome' => $conta->nome]]);
    }

    public function genero(Request $request): JsonResponse
    {
        $genero = $request->input('genero');
        $conta = $this->conta->trocarGenero($request->user(), is_string($genero) ? $genero : null);

        return response()->json(['usuario' => ['id' => $conta->id, 'genero' => $conta->genero]]);
    }

    public function senha(Request $request): JsonResponse
    {
        $emailEnviado = $this->conta->trocarSenha(
            $request->user(),
            $this->texto($request, 'senha_atual'),
            $this->texto($request, 'senha_nova'),
            $this->texto($request, 'senha_nova_confirmacao'),
            $this->sessaoAtual($request),
            $this->chaveAtual($request),
        );

        return response()->json(['email_enviado' => $emailEnviado]);
    }

    public function email(Request $request): JsonResponse
    {
        $emailEnviado = $this->conta->pedirTrocaDeEmail(
            $request->user(), $this->texto($request, 'email_novo'), $this->texto($request, 'senha_atual'),
        );

        return response()->json(['email_enviado' => $emailEnviado]);
    }

    public function cancelarEmail(Request $request): JsonResponse
    {
        $this->conta->cancelarTrocaDeEmail($request->user());

        return response()->json(['sucesso' => true]);
    }

    public function confirmacao(Request $request): JsonResponse
    {
        return response()->json(['email_enviado' => $this->confirmacao->pedirPelaConta($request->user())]);
    }

    public function sairDosOutrosAparelhos(Request $request): JsonResponse
    {
        $quantos = $this->conta->sairDosOutrosAparelhos($request->user(), $this->sessaoAtual($request), $this->chaveAtual($request));

        return response()->json(['sessoes_encerradas' => $quantos]);
    }

    public function pedidoExclusao(Request $request): JsonResponse
    {
        $motivo = $request->input('motivo');
        Validator::make(['motivo' => $motivo], ['motivo' => ['nullable', 'string', 'max:2000']], [
            'motivo.*' => 'O motivo pode ter até 2000 letras.',
        ])->validate();

        return response()->json($this->conta->pedirExclusao($request->user(), is_string($motivo) ? $motivo : null));
    }

    /** O id da sessão desta requisição (o valor do cookie): só serve para NÃO apagá-la; nunca sai na resposta. */
    private function sessaoAtual(Request $request): ?string
    {
        return $request->hasSession() ? $request->session()->getId() : null;
    }

    /** Na chave de acesso de verdade (não no cookie do site), a chave desta requisição é a que fica. */
    private function chaveAtual(Request $request): ?int
    {
        $chave = $request->user()->currentAccessToken();

        return $chave instanceof PersonalAccessToken ? $chave->id : null;
    }

    private function texto(Request $request, string $campo): string
    {
        $valor = $request->input($campo);

        return is_string($valor) ? $valor : '';
    }
}
