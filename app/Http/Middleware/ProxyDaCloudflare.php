<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * DA5: atrás da Cloudflare, só ela é confiável para dizer o endereço de quem acessou, e o cabeçalho que ela escreve é o
 * `CF-Connecting-IP`. No pedido que chega por um endereço das faixas (`config('bovino.cloudflare.faixas')`), o
 * `X-Forwarded-For` passa a ser só esse valor (se for um endereço válido) ou sai. De outro endereço, nada muda: o cabeçalho
 * é ignorado e quem acessa não escolhe o próprio endereço.
 */
class ProxyDaCloudflare extends TrustProxies
{
    /** @return list<string> */
    private function faixas(): array
    {
        return (array) config('bovino.cloudflare.faixas', []);
    }

    protected function proxies()
    {
        return $this->faixas();
    }

    protected function headers()
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;
    }

    public function handle(Request $request, Closure $next)
    {
        if (IpUtils::checkIp((string) $request->server->get('REMOTE_ADDR'), $this->faixas())) {
            $ip = trim((string) $request->headers->get('CF-Connecting-IP'));

            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $request->headers->set('X-Forwarded-For', $ip);
            } else {
                $request->headers->remove('X-Forwarded-For');
            }
        }

        return parent::handle($request, $next);
    }
}
