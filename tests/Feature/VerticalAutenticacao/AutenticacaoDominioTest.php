<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Services\AuthService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 33 (Autenticação — Gestor/Produtor) — nasce
 * de VERTICAL-AUTENTICACAO.md e SCHEMA-CONTRATO-AUTENTICACAO.md. Primeiro
 * vertical cujo Service não recebe usuarioId (não existe ainda — é
 * exatamente o que este vertical cria).
 */
class AutenticacaoDominioTest extends TestCase
{
    use RefreshDatabase;

    private AuthService $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = app(AuthService::class);
    }

    public function test_registrar_com_email_cria_usuario_com_senha_hasheada(): void
    {
        $usuario = $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->assertSame('José', $usuario->nome);
        $this->assertSame(0, $usuario->tokens()->count());
        $this->assertSame(0, $usuario->tokens()->count());
        $this->assertNotSame('senha123', $usuario->senha);
        $this->assertTrue(password_verify('senha123', $usuario->senha));
    }

    public function test_registrar_com_celular_tambem_e_valido(): void
    {
        $usuario = $this->auth->registrar('José', null, '69999999999', 'senha123');

        $this->assertSame('69999999999', $usuario->celular);
    }

    public function test_registrar_sem_email_nem_celular_e_recusado(): void
    {
        $this->expectException(DomainException::class);
        $this->auth->registrar('José', null, null, 'senha123');
    }

    public function test_registrar_email_duplicado_e_recusado_com_mensagem_clara(): void
    {
        $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->expectException(DomainException::class);
        $this->auth->registrar('Outro', 'jose@fazenda.com', null, 'outrasenha');
    }

    public function test_login_com_email_e_senha_correta_devolve_o_usuario_sem_token(): void
    {
        $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $usuario = $this->auth->login('jose@fazenda.com', 'senha123');

        $this->assertSame('José', $usuario->nome);
        $this->assertSame(0, $usuario->tokens()->count());
    }

    /** DA5: entrar é só com e-mail; o celular deixou de ser identificador. */
    public function test_login_com_celular_e_recusado_com_a_mesma_mensagem_da_senha_errada(): void
    {
        $this->auth->registrar('José', null, '69999999999', 'senha123');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Credenciais inválidas.');
        $this->auth->login('69999999999', 'senha123');
    }

    /** DA5: o e-mail é comparado em minúsculas e sem espaços nas pontas. */
    public function test_login_com_email_em_maiusculas_e_com_espacos_entra(): void
    {
        $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $usuario = $this->auth->login('  JOSE@Fazenda.COM ', 'senha123');

        $this->assertSame('José', $usuario->nome);
    }

    public function test_login_com_senha_errada_e_recusado_com_mensagem_generica(): void
    {
        $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $this->expectException(DomainException::class);
        $this->auth->login('jose@fazenda.com', 'senha-errada');
    }

    /** Nunca revela se o identificador existe (SCHEMA-CONTRATO-AUTENTICACAO.md §4). */
    public function test_login_com_identificador_inexistente_e_recusado_com_mesma_mensagem(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Credenciais inválidas.');
        $this->auth->login('naoexiste@fazenda.com', 'qualquer');
    }

    public function test_logout_revoga_o_token_atual(): void
    {
        $this->auth->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $usuario = $this->auth->login('jose@fazenda.com', 'senha123');

        $tokenId = $usuario->createToken('teste')->accessToken->id;
        $this->assertNotNull(PersonalAccessToken::find($tokenId));

        // Simula a requisição autenticada carregando o token atual, mesmo
        // padrão de currentAccessToken() usado pelo Controller real.
        $usuario->withAccessToken(PersonalAccessToken::find($tokenId));
        $this->auth->logout($usuario);

        $this->assertNull(PersonalAccessToken::find($tokenId));
    }
}
