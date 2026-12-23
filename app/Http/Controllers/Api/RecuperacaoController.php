<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfirmacaoDeEmailService;
use App\Services\RecuperacaoDeSenhaService;
use App\Support\CaminhoDoCadastro;
use App\Support\EnderecoDeEmail;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Rotas sem login da conta (DA7): confirmar o e-mail, reenviar a confirmação, "Esqueci minha senha" e a senha nova.
 * Nenhuma abre sessão. As duas que pedem e-mail respondem sempre a mesma coisa, com ou sem conta.
 */
class RecuperacaoController extends Controller
{
    public function __construct(
        private readonly ConfirmacaoDeEmailService $confirmacao,
        private readonly RecuperacaoDeSenhaService $recuperacao,
    ) {}

    public function confirmarEmail(Request $request): JsonResponse
    {
        return response()->json($this->confirmacao->confirmar($this->texto($request, 'token')));
    }

    public function reenviarConfirmacao(Request $request): JsonResponse
    {
        $this->confirmacao->reenviarSemLogin($this->email($request), CaminhoDoCadastro::de($request->input('caminho')));

        return response()->json([
            'mensagem' => 'Se este e-mail tiver uma conta ainda não confirmada, enviamos um novo link. Ele vale por 48 horas.',
        ], 202);
    }

    public function esqueciSenha(Request $request): JsonResponse
    {
        $this->recuperacao->esqueci($this->email($request));

        return response()->json([
            'mensagem' => 'Se este e-mail tiver conta, enviamos um link para criar uma senha nova. Ele vale por 1 hora.',
        ], 202);
    }

    public function redefinirSenha(Request $request): JsonResponse
    {
        $this->recuperacao->redefinir(
            $this->texto($request, 'token'),
            $this->texto($request, 'senha_nova'),
            $this->texto($request, 'senha_nova_confirmacao'),
        );

        return response()->json(['mensagem' => 'Senha trocada. Entre com a nova senha.']);
    }

    private function email(Request $request): string
    {
        return EnderecoDeEmail::normalizar($request->input('email')) ?? throw new DomainException('Informe um e-mail válido.');
    }

    private function texto(Request $request, string $campo): string
    {
        $valor = $request->input($campo);

        return is_string($valor) ? $valor : '';
    }
}
