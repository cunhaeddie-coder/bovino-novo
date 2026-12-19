<?php

use App\Exceptions\FazendaNaoEncontrada;
use App\Exceptions\PedeConfirmacao;
use App\Exceptions\RecusaPorFato;
use App\Http\Middleware\LimiteAtomico;
use App\Http\Middleware\MotoristaAprovado;
use App\Http\Middleware\ProxyDaCloudflare;
use App\Http\Middleware\SessaoComPrazoAbsoluto;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Achado real (smoke test HTTP, não capturado pelos testes de
        // feature): API pura, sem nenhuma rota "login" nomeada. O padrão do
        // framework (Authenticate::unauthenticated()) tenta redirect_to
        // route('login') quando a requisição não pede JSON explicitamente
        // (Accept header ausente) — vira RouteNotFoundException, 500 cru,
        // em vez do 401 esperado. redirectUsing(null) força sempre a
        // exceção JSON, nunca tenta redirecionar.
        Authenticate::redirectUsing(fn () => null);

        // DA11 (A12): sessão em cookie do Sanctum (modo de site próprio) e o
        // prazo de 30 dias desde o login, depois do início da sessão.
        // DA5: o endereço real vem do CF-Connecting-IP, só quando o pedido chega por uma faixa da Cloudflare.
        $middleware->replace(TrustProxies::class, ProxyDaCloudflare::class);

        // DA5b: o `throttle` conta antes de conferir. O alias() troca a lista inteira de apelidos próprios:
        // quem precisar de outro apelido o acrescenta nesta mesma chamada.
        // `motorista.aprovado` (DE15): as rotas de lance e de pedidos só para o motorista aprovado.
        $middleware->alias(['throttle' => LimiteAtomico::class, 'motorista.aprovado' => MotoristaAprovado::class]);

        $middleware->statefulApi();
        $middleware->appendToGroup('api', SessaoComPrazoAbsoluto::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Toda a camada de domínio (32 verticais) lança DomainException pra
        // recusa de regra de negócio — nunca existiu tradução pra resposta
        // HTTP até este vertical (Autenticação, 1ª rota HTTP real do
        // projeto). 422, não 500: é rejeição de regra, não erro do servidor.
        $exceptions->render(function (DomainException $e, Request $request) {
            // DA12: a recusa de acesso à fazenda é uma só, com o `codigo` e sem número.
            if ($e instanceof FazendaNaoEncontrada && $request->is('api/*')) {
                return response()->json(['mensagem' => FazendaNaoEncontrada::MENSAGEM, 'codigo' => FazendaNaoEncontrada::CODIGO], 422);
            }
            // DPA4: a pergunta do parto (240 a 329 dias de outro parto) volta como 422 com o `codigo` e o dia do parto vizinho.
            if ($e instanceof PedeConfirmacao && $request->is('api/*')) {
                return response()->json(['mensagem' => $e->getMessage(), 'codigo' => PedeConfirmacao::CODIGO, 'pergunta' => ['parto_vizinho' => $e->partoVizinho]], 422);
            }
            // LC6: o desfazer que um fato posterior segura leva o fato ao lado da frase, para o atalho da tela.
            if ($e instanceof RecusaPorFato && $request->is('api/*')) {
                return response()->json(['mensagem' => $e->getMessage(), 'fato' => $e->fato], 422);
            }
            if ($request->is('api/*')) {
                return response()->json(['mensagem' => $e->getMessage()], 422);
            }
        });

        // DAr8 (RT01): num pedido à API a recusa já vira 422 pra quem pediu; no registro
        // fica uma linha INFO, sem rastro, e não um ERROR. Fora de pedido (fila, comando,
        // agendador) ninguém recebe o 422: lá é defeito e segue o registro padrão (ERROR).
        $exceptions->report(function (DomainException $e) {
            $pedido = request();
            if (! $pedido->is('api/*')) {
                return null;
            }

            Log::info('Recusa de regra: '.$e->getMessage(), [
                'metodo' => $pedido->method(),
                'caminho' => $pedido->path(),
                'usuario_id' => $pedido->user()?->getAuthIdentifier(),
            ]);

            return false;
        });
    })->create();
