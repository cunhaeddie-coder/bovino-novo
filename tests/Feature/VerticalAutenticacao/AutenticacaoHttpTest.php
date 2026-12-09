<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Primeiro teste HTTP real do projeto — os 32 verticais anteriores só
 * exercitavam Services diretamente. SCHEMA-CONTRATO-AUTENTICACAO.md §5:
 * Controllers são thin wrapper, nenhuma lógica de domínio neles — este
 * teste prova a rota real, ponta a ponta (roteamento + middleware +
 * Controller + Service + resposta JSON), não só o Service isolado.
 */
class AutenticacaoHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrar_via_http_retorna_202_sem_usuario_nem_senha(): void
    {
        Mail::fake();

        $resposta = $this->postJson('/api/auth/registrar', [
            'nome' => 'José', 'genero' => 'masculino', 'email' => 'jose@fazenda.com', 'senha' => 'Capim-Santo-47', 'senha_confirmacao' => 'Capim-Santo-47',
            'termos_versao' => config('bovino.termos.versao'),
        ]);

        $resposta->assertStatus(202);
        $resposta->assertJsonMissingPath('usuario');
        $resposta->assertJsonMissingPath('token');
        $this->assertStringNotContainsString('Capim-Santo-47', $resposta->getContent());
    }

    public function test_login_via_http_retorna_usuario_sem_token(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $resposta = $this->withHeader('Origin', 'https://homolog.bovino.agr.br')->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'senha123',
        ]);

        $resposta->assertStatus(200);
        $resposta->assertJsonStructure(['usuario']);
        $resposta->assertJsonMissingPath('token');
    }

    /**
     * Achado real ao integrar o frontend: o front precisa saber a Fazenda
     * do usuário logo após o login (pra escopar toda chamada seguinte),
     * sem um 2º round-trip a /api/auth/eu. login() ficava inconsistente
     * com eu() (que já carrega papeis.fazenda) — corrigido pra carregar
     * igual nos dois.
     */
    public function test_login_via_http_ja_retorna_papeis_da_fazenda(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        $resposta = $this->withHeader('Origin', 'https://homolog.bovino.agr.br')->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'senha123',
        ]);

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('usuario.papeis.0.fazenda.nome', 'Fazenda Alegria');
    }

    public function test_login_com_senha_errada_via_http_retorna_422(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');

        $resposta = $this->withHeader('Origin', 'https://homolog.bovino.agr.br')->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'errada',
        ]);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Credenciais inválidas.');
    }

    public function test_rota_eu_sem_token_retorna_401(): void
    {
        $this->getJson('/api/auth/eu')->assertStatus(401);
    }

    /** Prova de ponta a ponta: chave de acesso por cabeçalho (Bearer, DA11: serviços e comandos) autentica uma rota protegida real. */
    public function test_rota_eu_com_chave_por_cabecalho_retorna_usuario_com_papeis(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        $token = $usuario->createToken('teste')->plainTextToken;

        $resposta = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/eu');

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('usuario.nome', 'José');
        $resposta->assertJsonPath('usuario.papeis.0.fazenda.nome', 'Fazenda Alegria');
    }

    public function test_logout_via_http_revoga_o_token(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $token = $usuario->createToken('teste')->plainTextToken;
        $tokenId = explode('|', $token)[0];

        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/auth/logout')->assertStatus(200);

        // Achado de harness de teste, não de produto: RequestGuard::user()
        // cacheia o usuário resolvido na própria instância do guard
        // ("não queremos buscar a cada chamada" — comentário do framework).
        // No teste, postJson()/getJson() reaproveitam o mesmo container
        // dentro do mesmo método, então uma 2ª chamada HTTP aqui reusaria o
        // guard já resolvido, nunca reconsultando o banco — falso negativo,
        // nunca reproduz o request real (cada request de produção tem seu
        // próprio container). Verificação real e direta: o token some do
        // banco, mesma prova que AutenticacaoDominioTest já faz no Service.
        $this->assertNull(PersonalAccessToken::find($tokenId));
    }
}
