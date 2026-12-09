<?php

namespace Tests\Feature\VerticalConta\Apoio;

use App\Mail\EmailDaConta;
use App\Models\Usuario;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Ajudantes dos testes da Minha conta e da recuperação de senha (itens 2 da etapa 3).
 */
trait AjudaDaConta
{
    protected const SITE = 'https://homolog.bovino.agr.br';

    protected function pessoa(string $nome, string $email, string $senha = 'senha-antiga-1', bool $confirmado = true): Usuario
    {
        $usuario = Usuario::create(['nome' => $nome, 'email' => $email, 'senha' => Hash::make($senha), 'eh_administrador' => false]);
        if ($confirmado) {
            $usuario->forceFill(['email_confirmado_em' => now()])->save();
        }

        return $usuario->fresh();
    }

    /** O token em claro de um link: o que vem depois de "#t=" no endereço do e-mail enviado. */
    protected function tokenDoEmail(string $classe, string $destino): string
    {
        $enviados = Mail::sent($classe, fn (EmailDaConta $mail) => $mail->hasTo($destino));
        $this->assertCount(1, $enviados, "Esperava 1 e-mail {$classe} para {$destino}.");
        $link = $enviados->first()->link;
        $this->assertStringContainsString('#t=', (string) $link);

        return substr($link, strpos($link, '#t=') + 3);
    }

    protected function comoSite(array $cookies = [])
    {
        // Cada requisição real tem o próprio container: zera o que o Store e o guard guardam entre chamadas.
        app('auth')->forgetGuards();
        // O driver de sessão `database` grava o user_id pelo guard padrão do container: sem isto, a segunda pessoa herdaria a primeira.
        app()->forgetInstance('auth.driver');
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');

        $teste = $this->withCredentials()->withHeaders(['Origin' => self::SITE, 'Referer' => self::SITE.'/entrar']);
        foreach ($cookies as $nome => $valor) {
            $teste = $teste->withCookie($nome, $valor);
        }

        return $teste;
    }

    /** Entra pelo site (cookie de sessão) e devolve o cookie, pronto para o `comoSite`. */
    protected function entrarPeloSite(string $email, string $senha, ?string $navegador = null): array
    {
        $teste = $this->comoSite();
        if ($navegador !== null) {
            $teste = $teste->withHeader('User-Agent', $navegador);
        }

        $resposta = $teste->postJson('/api/auth/login', ['identificador' => $email, 'senha' => $senha]);
        $resposta->assertOk();
        $nome = config('session.cookie');
        $cookie = $resposta->getCookie($nome, false);
        $this->assertNotNull($cookie, 'o login do site deve gravar o cookie de sessão');

        return [$nome => CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false))];
    }
}
