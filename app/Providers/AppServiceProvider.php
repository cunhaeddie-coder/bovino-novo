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

            // O aceitar criando a conta (DA5c) sem convite que vale conta só por endereço: não há e-mail para contar.
            return array_filter([
                Limit::perHour(5)->by('criar-conta-ip|'.$request->ip())->response($resposta),
                $email === '' ? null : Limit::perHour(3)->by('criar-conta-email|'.sha1($email))->response($resposta),
            ]);
        });

        // DA5 (item 5): convidar e reenviar convite, na mesma contagem: 10 por hora por conta e 20 por dia por fazenda.
        RateLimiter::for('convidar', function (Request $request) {
            return [
                Limit::perHour(10)->by('convidar-conta|'.$request->user()?->getAuthIdentifier())
                    ->response(fn (Request $request, array $headers) => response()->json([
                        'mensagem' => 'Muitos convites em pouco tempo. Tente de novo mais tarde.',
                    ], 429, $headers)),
                Limit::perDay(20)->by('convidar-fazenda|'.(int) $request->route('fazenda'))
                    ->response(fn (Request $request, array $headers) => response()->json([
                        'mensagem' => 'Esta fazenda já enviou muitos convites hoje. Tente amanhã.',
                    ], 429, $headers)),
            ];
        });

        // Pacote 7 (DE16): os envios da tela de campo, 120 por minuto por conta (um envio guardado no celular pode chegar em rajada).
        RateLimiter::for('envios-campo', function (Request $request) {
            return Limit::perMinute(120)->by('envios-campo|'.$request->user()?->getAuthIdentifier())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitos envios em pouco tempo. Tente de novo em instantes.',
                ], 429, $headers));
        });

        // Pacote 6 (DE15): o lance do motorista (30 por hora por conta) e o cadastro "Sou motorista" (5 por hora por conta).
        RateLimiter::for('lance-frete', function (Request $request) {
            return Limit::perHour(30)->by('lance-frete|'.$request->user()?->getAuthIdentifier())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitos lances em pouco tempo. Tente de novo mais tarde.',
                ], 429, $headers));
        });
        RateLimiter::for('cadastro-motorista', function (Request $request) {
            return Limit::perHour(5)->by('cadastro-motorista|'.$request->user()?->getAuthIdentifier())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitos envios do cadastro em pouco tempo. Tente de novo mais tarde.',
                ], 429, $headers));
        });

        // DA5 (item 2): "Esqueci minha senha", 3 a cada 15 minutos por e-mail e 10 por hora por endereço.
        RateLimiter::for('esqueci-senha', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinutes(15, 3)->by('esqueci-email|'.sha1($email))
                    ->response(fn (Request $request, array $headers) => response()->json([
                        'mensagem' => 'Muitos pedidos para este e-mail. Espere 15 minutos.',
                    ], 429, $headers)),
                Limit::perHour(10)->by('esqueci-ip|'.$request->ip())
                    ->response(fn (Request $request, array $headers) => response()->json([
                        'mensagem' => 'Muitos pedidos deste endereço. Tente de novo mais tarde.',
                    ], 429, $headers)),
            ];
        });

        // Reenviar a confirmação do e-mail sem login: 3 a cada 15 minutos por e-mail.
        RateLimiter::for('reenviar-confirmacao', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return Limit::perMinutes(15, 3)->by('reenviar-confirmacao|'.sha1($email))
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitos pedidos para este e-mail. Espere 15 minutos.',
                ], 429, $headers));
        });

        // Trocar o e-mail (Minha conta): 5 pedidos por hora por conta, com ou sem sucesso. A resposta diz se o endereço
        // já tem conta; sem limite, uma conta logada poderia perguntar isso sem fim (pedido do produtor, 09/12/2026).
        RateLimiter::for('trocar-email', function (Request $request) {
            return Limit::perHour(5)->by('trocar-email|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitos pedidos de troca de e-mail. Espere 1 hora.',
                ], 429, $headers));
        });

        // DA5d: a conferência de senha vazada chama um serviço de fora. 10 conferências a cada 15 minutos por endereço,
        // recusadas ou não, nas três telas de senha nova (cadastro, Minha conta e "Esqueci minha senha"). Quem conta é a
        // `SenhaNova` (a mesma `ContagemAtomica` da DA5b), e não um middleware: o cadastro confere antes do `criar-conta`.
        RateLimiter::for('conferir-senha', function (Request $request) {
            return Limit::perMinutes(15, 10)->by('conferir-senha|'.$request->ip());
        });

        // Usar um link (confirmar o e-mail, senha nova; no item 5, consultar e aceitar convite): 20 por minuto por endereço.
        RateLimiter::for('usar-link', function (Request $request) {
            return Limit::perMinute(20)->by('usar-link|'.$request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'mensagem' => 'Muitas tentativas com links. Tente de novo em '.$headers['Retry-After'].' segundos.',
                ], 429, $headers));
        });
    }
}
