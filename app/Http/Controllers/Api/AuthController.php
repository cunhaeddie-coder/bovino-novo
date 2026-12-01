<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SessaoComPrazoAbsoluto;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Thin wrapper — nenhuma regra de domínio aqui (SCHEMA-CONTRATO-
 * AUTENTICACAO.md §5). Toda decisão real mora em AuthService.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function registrar(Request $request)
    {
        $dados = $request->validate([
            'nome' => ['required', 'string'],
            'email' => ['nullable', 'string'],
            'celular' => ['nullable', 'string'],
            'senha' => ['required', 'string'],
        ]);

        $usuario = $this->auth->registrar($dados['nome'], $dados['email'] ?? null, $dados['celular'] ?? null, $dados['senha']);

        return response()->json(['usuario' => $usuario], 201);
    }

    public function login(Request $request)
    {
        $dados = $request->validate([
            'identificador' => ['required', 'string'],
            'senha' => ['required', 'string'],
        ]);

        $usuario = $this->auth->login($dados['identificador'], $dados['senha']);

        // DA11 (A12): sem token. A chave de acesso é o cookie de sessão
        // httpOnly; só o endereço do site (SANCTUM_STATEFUL_DOMAINS) tem sessão.
        if (! $request->hasSession()) {
            return response()->json(['mensagem' => 'Origem não autorizada para abrir sessão.'], 403);
        }

        Auth::guard('web')->login($usuario);
        $request->session()->regenerate();
        $request->session()->put(SessaoComPrazoAbsoluto::CHAVE, now()->timestamp);

        return response()->json(['usuario' => $usuario->load('papeis.fazenda')]);
    }

    /** Só planta o cookie XSRF-TOKEN (o middleware do Sanctum faz isso); o site chama antes do login. */
    public function csrf()
    {
        return response()->noContent();
    }

    public function logout(Request $request)
    {
        $this->auth->logout($request->user());

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['sucesso' => true]);
    }

    public function eu(Request $request)
    {
        return response()->json(['usuario' => $request->user()->load('papeis.fazenda')]);
    }
}
