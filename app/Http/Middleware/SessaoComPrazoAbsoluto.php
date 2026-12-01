<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * DA11 (A12): a sessão do site vence 30 dias depois do login, mesmo com uso
 * diário (o prazo de 7 dias sem uso é do próprio driver de sessão). O login
 * grava `autenticado_em`; aqui a sessão velha é destruída e a requisição
 * recusada com 401. Requisição sem sessão (chave de acesso por cabeçalho) passa.
 */
class SessaoComPrazoAbsoluto
{
    public const CHAVE = 'autenticado_em';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->session()->has(self::CHAVE)) {
            $limite = Carbon::now()->subMinutes((int) config('session.absolute_lifetime'));

            if (Carbon::createFromTimestamp($request->session()->get(self::CHAVE))->lt($limite)) {
                auth()->guard('web')->logout();
                $request->session()->invalidate();

                return response()->json(['mensagem' => 'Sessão expirada. Entre novamente.'], 401);
            }
        }

        return $next($request);
    }
}
