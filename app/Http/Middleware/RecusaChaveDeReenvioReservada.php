<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A chave de reenvio que vem do cliente não pode usar o espaço das chaves que
 * os serviços derivam por dentro (`<chave>:venda`, `forma-pagamento-<id>`,
 * `sugestao-<id>`). Uma regra só, para toda rota que recebe `chave_idempotencia`.
 */
class RecusaChaveDeReenvioReservada
{
    /** @var array<int, string> */
    public const PREFIXOS_RESERVADOS = ['forma-pagamento-', 'sugestao-'];

    public static function reservada(mixed $chave): bool
    {
        if (! is_string($chave)) {
            return false;
        }

        if (str_contains($chave, ':')) {
            return true;
        }

        foreach (self::PREFIXOS_RESERVADOS as $prefixo) {
            if (stripos($chave, $prefixo) === 0) {
                return true;
            }
        }

        return false;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::reservada($request->input('chave_idempotencia'))) {
            return response()->json([
                'mensagem' => 'A chave de reenvio não pode ter ":" nem começar com "forma-pagamento-" ou "sugestao-".',
            ], 422);
        }

        return $next($request);
    }
}
