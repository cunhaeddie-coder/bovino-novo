<?php

namespace App\Http\Middleware;

use App\Services\TermosService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;

/**
 * DA8 (item 3): o porteiro dos termos. No grupo `auth:sanctum`, só para requisição do site: conta sem aceite da
 * versão atual recebe 409 `termos_pendentes`, antes de qualquer efeito. As rotas da conta (`routes/conta.php`) ficam
 * fora do grupo e, por isso, livres. A chave de acesso e o teste por `actingAs` não vêm do site e não passam por aqui.
 */
class ExigeTermosAceitos
{
    public function __construct(private readonly TermosService $termos) {}

    public function handle(Request $request, Closure $next): Response
    {
        $conta = $request->user();

        if ($conta !== null && EnsureFrontendRequestsAreStateful::fromFrontend($request) && $this->termos->pendente($conta)) {
            return response()->json([
                'mensagem' => 'Aceite a versão nova dos termos para continuar.',
                'codigo' => 'termos_pendentes',
            ], 409);
        }

        return $next($request);
    }
}
