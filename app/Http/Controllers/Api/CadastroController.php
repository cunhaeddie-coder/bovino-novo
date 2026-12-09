<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Rules\SenhaNova;
use App\Services\CadastroService;
use App\Services\TermosService;
use App\Support\EnderecoDeEmail;
use App\Support\Genero;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Cadastro (DA9). Controller fino: valida os campos e entrega ao `CadastroService`. Não abre sessão. */
class CadastroController extends Controller
{
    public function __construct(
        private readonly CadastroService $cadastro,
        private readonly TermosService $termos,
    ) {}

    public function registrar(Request $request): JsonResponse
    {
        $campo = fn (string $nome) => is_string($request->input($nome)) ? $request->input($nome) : '';
        $email = EnderecoDeEmail::normalizar($request->input('email'));
        $versaoAtual = $this->termos->versaoAtual();

        Validator::make([
            'nome' => trim($campo('nome')),
            'genero' => $campo('genero'),
            'email' => $email,
            'senha' => $campo('senha'),
            'senha_confirmacao' => $campo('senha_confirmacao'),
            'termos_versao' => $campo('termos_versao'),
        ], [
            'nome' => ['required', 'string', 'min:2', 'max:80'],
            'genero' => ['required', Rule::in(Genero::VALORES)],
            'email' => ['required', 'string'],
            'senha' => ['required', new SenhaNova],
            'senha_confirmacao' => ['same:senha'],
            'termos_versao' => ['required', "in:{$versaoAtual}"],
        ], [
            'nome.*' => 'Informe um nome de 2 a 80 letras.',
            'genero.*' => 'Escolha o gênero.',
            'email.*' => 'Informe um e-mail válido.',
            'senha.required' => 'A senha precisa ter pelo menos 8 caracteres.',
            'senha_confirmacao.same' => 'A confirmação não confere.',
            'termos_versao.*' => TermosService::MENSAGEM_VERSAO,
        ])->validate();

        $this->cadastro->cadastrar($campo('nome'), $campo('genero'), (string) $email, $campo('senha'));

        return response()->json([
            'mensagem' => "Enviamos um link para {$email}. Abra o e-mail para confirmar a conta.",
        ], 202);
    }
}
