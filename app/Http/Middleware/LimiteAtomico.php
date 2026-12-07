<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use LogicException;

/**
 * DA5b: o `throttle` do Laravel lê a contagem e só depois soma, e dez pedidos ao mesmo tempo passam todos.
 * Aqui cada limite soma primeiro e compara o valor devolvido. Acima do máximo, devolve o que já contou
 * neste pedido (a recusa por um limite não gasta o outro) e recusa com a resposta do limitador.
 */
class LimiteAtomico extends ThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        foreach ($limits as $limite) {
            if ($limite->afterCallback) {
                throw new LogicException('Limit::after() não é atômico: rever a DA5b.');
            }
        }

        $contados = [];

        foreach ($limits as $limite) {
            $contagem = $this->limiter->increment($limite->key, $limite->decaySeconds);

            if ($contagem > $limite->maxAttempts) {
                foreach ($contados as $anterior) {
                    $this->limiter->decrement($anterior->key, $anterior->decaySeconds);
                }

                throw $this->buildException($request, $limite->key, $limite->maxAttempts, $limite->responseCallback);
            }

            $contados[] = $limite;
        }

        $response = $next($request);

        foreach ($limits as $limite) {
            $response = $this->addHeaders(
                $response,
                $limite->maxAttempts,
                $this->calculateRemainingAttempts($limite->key, $limite->maxAttempts)
            );
        }

        return $response;
    }
}
