<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A12 / DA11: a chave de acesso do navegador vira cookie de sessão httpOnly
 * (Sanctum no modo de site próprio), com validade de 7 dias sem uso e 30 dias
 * desde o login. O CSRF é desligado pelo Laravel nos testes: quem prova esse
 * pedaço é o teste de tela do site.
 */
class SessaoCookieTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://homolog.bovino.agr.br';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sanctum.stateful' => ['homolog.bovino.agr.br'],
            'cors.allowed_origins' => [self::SITE],
        ]);
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
    }

    private function doSite(array $cookies = [])
    {
        // Cada requisição real tem o próprio container: zera o que o Store e o guard
        // guardam em memória entre chamadas do mesmo teste.
        app('session.store')->flush();
        app('auth')->forgetGuards();

        $teste = $this->withCredentials()->withHeaders(['Origin' => self::SITE, 'Referer' => self::SITE.'/entrar']);
        foreach ($cookies as $nome => $valor) {
            $teste = $teste->withCookie($nome, $valor);
        }

        return $teste;
    }

    private function entrar(): array
    {
        $resposta = $this->doSite()->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'senha123',
        ]);
        $resposta->assertOk();
        $nome = config('session.cookie');
        $cookie = $resposta->getCookie($nome, false);
        $this->assertNotNull($cookie, 'o login do site deve gravar o cookie de sessão');

        // o harness criptografa o cookie de ida: devolve o id da sessão em claro
        return [$nome => CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false))];
    }

    public function test_login_do_site_cria_a_sessao_httponly_e_nao_devolve_token(): void
    {
        $resposta = $this->doSite()->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'senha123',
        ]);

        $resposta->assertOk();
        $resposta->assertJsonPath('usuario.nome', 'José');
        $resposta->assertJsonMissingPath('token');
        $this->assertTrue($resposta->getCookie(config('session.cookie'), false)->isHttpOnly());
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_login_fora_do_endereco_do_site_nao_abre_sessao_nem_token(): void
    {
        $resposta = $this->postJson('/api/auth/login', [
            'identificador' => 'jose@fazenda.com', 'senha' => 'senha123',
        ]);

        $resposta->assertStatus(403);
        $resposta->assertJsonMissingPath('token');
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_rota_do_csrf_fica_dentro_de_api_e_devolve_204_com_o_cookie(): void
    {
        $resposta = $this->doSite()->get('/api/auth/csrf');

        $resposta->assertNoContent();
        $this->assertNotNull($resposta->getCookie('XSRF-TOKEN', false));
    }

    public function test_eu_funciona_com_a_sessao(): void
    {
        $cookies = $this->entrar();

        $this->doSite($cookies)->getJson('/api/auth/eu')
            ->assertOk()
            ->assertJsonPath('usuario.nome', 'José');
    }

    public function test_sair_invalida_a_sessao(): void
    {
        $cookies = $this->entrar();

        $this->doSite($cookies)->postJson('/api/auth/logout')->assertOk();

        app('auth')->forgetGuards();
        $this->doSite($cookies)->getJson('/api/auth/eu')->assertStatus(401);
    }

    public function test_sete_dias_sem_uso_vence_a_sessao(): void
    {
        $cookies = $this->entrar();

        $this->travelTo(now()->addDays(7));
        $this->travelTo(now()->addMinute());

        $this->doSite($cookies)->getJson('/api/auth/eu')->assertStatus(401);
    }

    public function test_usando_a_cada_dia_a_sessao_segue_viva_ate_o_prazo_absoluto(): void
    {
        $cookies = $this->entrar();

        for ($dia = 1; $dia <= 29; $dia++) {
            $this->travelTo(now()->addDay());
            $this->doSite($cookies)->getJson('/api/auth/eu')->assertOk();
        }
    }

    public function test_trinta_dias_depois_do_login_vence_mesmo_com_uso_diario(): void
    {
        $cookies = $this->entrar();

        for ($dia = 1; $dia <= 29; $dia++) {
            $this->travelTo(now()->addDay());
            $this->doSite($cookies)->getJson('/api/auth/eu')->assertOk();
        }

        $this->travelTo(now()->addDay());
        $this->travelTo(now()->addMinute());

        $this->doSite($cookies)->getJson('/api/auth/eu')
            ->assertStatus(401)
            ->assertJsonStructure(['mensagem']);
    }

    public function test_cors_libera_so_a_origem_do_site_com_credenciais(): void
    {
        $permitida = $this->call('OPTIONS', '/api/auth/login', [], [], [], [
            'HTTP_ORIGIN' => self::SITE,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ]);
        $permitida->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $permitida->assertHeader('Access-Control-Allow-Credentials', 'true');

        $outra = $this->call('OPTIONS', '/api/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://outro-site.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $this->assertNotSame('https://outro-site.example', $outra->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_token_antigo_vence_em_sete_dias(): void
    {
        $usuario = Usuario::first();
        $token = $usuario->createToken('antigo')->plainTextToken;

        $this->travelTo(now()->addDays(6));
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/eu')->assertOk();

        app('auth')->forgetGuards();
        $this->travelTo(now()->addDays(2));
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/eu')->assertStatus(401);
    }

    public function test_tabela_sessions_existe_com_as_colunas_do_driver_database(): void
    {
        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasColumns('sessions', ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity']));
    }

    public function test_usuario_devolve_a_coluna_senha_como_hash_da_sessao(): void
    {
        $usuario = Usuario::first();
        $this->assertSame($usuario->senha, $usuario->getAuthPassword());
    }
}
