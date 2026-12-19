<?php

namespace App\Http\Middleware;

use App\Models\Motorista;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * DE15 (LFR6, INV-029): as rotas do motorista que mostram pedidos ou aceitam lance só passam para o motorista aprovado. A recusa é
 * uma só, para quem não tem cadastro, o pendente, o reprovado e a conta de uma fazenda: não diz nada do pedido nem confirma que ele existe.
 */
class MotoristaAprovado
{
    public const FRASE = 'Seu cadastro de motorista ainda não foi aprovado.';

    public function handle(Request $request, Closure $next): Response
    {
        $aprovado = $request->user() !== null && Motorista::where('usuario_id', $request->user()->getAuthIdentifier())->where('status', 'aprovado')->exists();

        if (! $aprovado) {
            return response()->json(['mensagem' => self::FRASE], 403);
        }

        return $next($request);
    }
}
