<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AbreSessaoDoSite;
use App\Http\Controllers\Controller;
use App\Http\Middleware\LimiteAtomico;
use App\Models\Fazenda;
use App\Rules\SenhaNova;
use App\Services\Acesso;
use App\Services\ConviteService;
use App\Services\TermosService;
use App\Support\EnderecoDeEmail;
use App\Support\Genero;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Convidar e cuidar do convite (DA14, item 5). Controller fino: valida os campos e entrega ao `ConviteService`.
 * Convidar e reenviar contam no limite `convidar` (10 por hora por conta, 20 por dia por fazenda, a mesma contagem), depois do
 * `Acesso` e dos campos, e fora da transação (DA5b). Consultar e aceitar usam o limite `usar-link` pela rota. O aceitar criando a
 * conta também conta no `criar-conta`, só com os campos completos (DA5c), e abre a sessão pela mesma peça do login.
 */
class ConviteController extends Controller
{
    use AbreSessaoDoSite;

    public function __construct(
        private readonly ConviteService $convites,
        private readonly TermosService $termos,
    ) {}

    public function convidar(Request $request, int $fazenda): JsonResponse
    {
        app(Acesso::class)->garantirDono($request->user()->id, $fazenda);

        $campo = fn (string $nome) => is_string($request->input($nome)) ? $request->input($nome) : '';
        $email = EnderecoDeEmail::normalizar($request->input('email'));

        Validator::make([
            'nome' => trim($campo('nome')),
            'email' => $email,
            'papel' => $campo('papel'),
            'chave_idempotencia' => $campo('chave_idempotencia'),
        ], [
            'nome' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'string'],
            'papel' => ['required', Rule::in(['dono', 'gerente', 'vaqueiro'])],
            'chave_idempotencia' => ['required', 'string', 'max:80'],
        ], [
            'nome.*' => 'Informe um nome de 2 a 80 letras.',
            'email.*' => 'Informe um e-mail válido.',
            'papel.*' => 'Escolha o papel.',
            'chave_idempotencia.*' => 'Pedido inválido. Recarregue a página e tente de novo.',
        ])->validate();

        return app(LimiteAtomico::class)->handle($request, function () use ($request, $fazenda, $campo, $email) {
            $resultado = $this->convites->convidar($request->user()->id, $fazenda, trim($campo('nome')), (string) $email, $campo('papel'), $campo('chave_idempotencia'));

            return response()->json($resultado, $resultado['reenvio_detectado'] ? 200 : 201);
        }, 'convidar');
    }

    public function reenviar(Request $request, int $fazenda, int $convite): JsonResponse
    {
        app(Acesso::class)->garantirDono($request->user()->id, $fazenda);

        return app(LimiteAtomico::class)->handle($request, fn () => response()->json(
            $this->convites->reenviar($request->user()->id, $fazenda, $convite)
        ), 'convidar');
    }

    public function cancelar(Request $request, int $fazenda, int $convite): JsonResponse
    {
        $this->convites->cancelar($request->user()->id, $fazenda, $convite);

        return response()->json(['sucesso' => true]);
    }

    public function consultar(Request $request): JsonResponse
    {
        return response()->json($this->convites->consultar($this->texto($request, 'token')));
    }

    public function aceitar(Request $request): JsonResponse
    {
        $resultado = $this->convites->aceitar($request->user(), $this->texto($request, 'token'));

        return response()->json(['fazenda' => $this->fazenda($resultado)]);
    }

    public function aceitarCriandoConta(Request $request): JsonResponse
    {
        // Só do endereço do site, como o login: a mesma conferência e a mesma frase, antes de qualquer coisa.
        if ($recusa = $this->recusaDeOrigem($request)) {
            return $recusa;
        }

        $campo = fn (string $nome) => $this->texto($request, $nome);
        $versaoAtual = $this->termos->versaoAtual();

        // A validação dos campos vem antes de olhar o convite, como no cadastro.
        Validator::make([
            'nome' => trim($campo('nome')),
            'genero' => $campo('genero'),
            'senha' => $campo('senha'),
            'senha_confirmacao' => $campo('senha_confirmacao'),
            'termos_versao' => $campo('termos_versao'),
        ], [
            'nome' => ['required', 'string', 'min:2', 'max:80'],
            'genero' => ['required', Rule::in(Genero::VALORES)],
            'senha' => ['required', new SenhaNova(conferirVazamento: false)],
            'senha_confirmacao' => ['same:senha'],
            'termos_versao' => ['required', "in:{$versaoAtual}"],
        ], [
            'nome.*' => 'Informe um nome de 2 a 80 letras.',
            'genero.*' => 'Escolha o gênero.',
            'senha.required' => 'A senha precisa ter pelo menos 8 caracteres.',
            'senha_confirmacao.same' => 'A confirmação não confere.',
            'termos_versao.*' => TermosService::MENSAGEM_VERSAO,
        ])->validate();

        $vazada = SenhaNova::erro($campo('senha'));
        if ($vazada !== null) {
            throw ValidationException::withMessages(['senha' => $vazada]);
        }

        // O limite de criar conta conta por endereço e, quando o convite vale, pelo e-mail dele (DA5c).
        $request->merge(['email' => $this->convites->emailDoConviteValido($campo('token')) ?? '']);

        return app(LimiteAtomico::class)->handle($request, function () use ($request, $campo) {
            $resultado = $this->convites->aceitarCriandoConta($campo('token'), $campo('nome'), $campo('genero'), $campo('senha'));
            $this->abrirSessao($request, $resultado['usuario']);

            return response()->json([
                'usuario' => $resultado['usuario']->carregarPapeisAtivos(),
                'fazenda' => $this->fazenda($resultado),
            ], 201);
        }, 'criar-conta');
    }

    /** @param  array{fazenda: Fazenda, papel: string}  $resultado */
    private function fazenda(array $resultado): array
    {
        $fazenda = $resultado['fazenda'];

        return ['id' => $fazenda->id, 'nome' => $fazenda->nome, 'estado' => $fazenda->estado, 'fuso' => $fazenda->fuso, 'papel' => $resultado['papel']];
    }

    private function texto(Request $request, string $campo): string
    {
        $valor = $request->input($campo);

        return is_string($valor) ? $valor : '';
    }
}
