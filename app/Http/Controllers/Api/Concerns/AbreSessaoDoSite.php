<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Http\Middleware\SessaoComPrazoAbsoluto;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A sessão do site (DA11, A12): sem token; a chave de acesso é o cookie de sessão httpOnly, e só o endereço do site
 * (SANCTUM_STATEFUL_DOMAINS) tem sessão. O login e o "aceitar criando a conta" (DA14) usam esta mesma peça, a mesma
 * conferência e a mesma frase.
 */
trait AbreSessaoDoSite
{
    /** A recusa de quem pede de fora do endereço do site, ou `null` se a requisição tem sessão. */
    protected function recusaDeOrigem(Request $request): ?JsonResponse
    {
        return $request->hasSession() ? null : response()->json(['mensagem' => 'Origem não autorizada para abrir sessão.'], 403);
    }

    protected function abrirSessao(Request $request, Usuario $usuario): void
    {
        Auth::guard('web')->login($usuario);
        $request->session()->regenerate();
        $request->session()->put(SessaoComPrazoAbsoluto::CHAVE, now()->timestamp);
    }
}
