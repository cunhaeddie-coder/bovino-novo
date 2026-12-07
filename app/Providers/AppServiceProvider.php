<?php

namespace App\Providers;

use App\Support\ContagemAtomica;
use Illuminate\Cache\RateLimiter as LimitadorDoLaravel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // DA5b: a contagem atômica no lugar do RateLimiter do Laravel. `extend`, nunca `singleton`:
        // o CacheServiceProvider é adiado e, ao carregar, reescreveria a ligação.
        $this->app->extend(LimitadorDoLaravel::class, fn ($limitador, $app) => new ContagemAtomica(
            $app->make('cache')->driver($app['config']->get('cache.limiter'))
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // DA5: limitadores com nome. Corpo no mesmo formato {mensagem} que o site já mostra.
        // Entrar: 5 por minuto por e-mail + endereço real. A chave usa o e-mail como chegou (em minúsculas),
        // nunca se ele existe: o 429 não revela cadastro (SCHEMA-CONTRATO-AUTENTICACAO.md §4).
        RateLimiter::for('entrar', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('identificador')));

            return Limit::perMinute(5)
                ->by($email.'|'.$request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitas tentativas de login. Tente de novo em '.$headers['Retry-After'].' segundos.',
                ], 429, $headers));
        });

        // Criar conta: 5 por hora por endereço e 3 por hora por e-mail.
        RateLimiter::for('criar-conta', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));
            $resposta = fn (Request $request, array $headers) => response()->json([
                'mensagem' => 'Muitos cadastros em pouco tempo. Tente de novo mais tarde.',
            ], 429, $headers);

            return [
                Limit::perHour(5)->by('criar-conta-ip|'.$request->ip())->response($resposta),
                Limit::perHour(3)->by('criar-conta-email|'.sha1($email))->response($resposta),
            ];
        });
    }
}
