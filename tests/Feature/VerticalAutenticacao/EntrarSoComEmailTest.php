<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** DA5: o campo da rota segue `identificador`, mas só vale e-mail. */
class EntrarSoComEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', '69999999999', 'senha123');
    }

    private function entrar(string $identificador, string $senha = 'senha123')
    {
        return $this->withHeader('Origin', 'https://homolog.bovino.agr.br')
            ->postJson('/api/auth/login', ['identificador' => $identificador, 'senha' => $senha]);
    }

    public function test_celular_recebe_credenciais_invalidas_mesmo_com_a_senha_certa(): void
    {
        $this->entrar('69999999999')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Credenciais inválidas.');
    }

    public function test_email_com_maiusculas_e_espacos_entra(): void
    {
        $this->entrar('  JOSE@Fazenda.com ')
            ->assertStatus(200)
            ->assertJsonPath('usuario.nome', 'José');
    }

    public function test_email_certo_continua_entrando(): void
    {
        $this->entrar('jose@fazenda.com')->assertStatus(200);
    }

    /** DA5: o hash fixo vive no cache (não em static, que no PHP-FPM some a cada pedido): calculado uma vez e reaproveitado. */
    public function test_email_sem_conta_nao_recalcula_o_hash_fixo_a_cada_pedido(): void
    {
        $this->assertFalse(Cache::has('entrar:hash-fixo'));

        $this->entrar('ninguem@fazenda.com')->assertStatus(422);
        $primeiro = Cache::get('entrar:hash-fixo');
        $this->assertNotNull($primeiro);

        // Cada Hash::make gera um sal novo: o mesmo valor depois do 2º pedido prova que não houve outro Hash::make.
        $this->entrar('outro@fazenda.com')->assertStatus(422);
        $this->assertSame($primeiro, Cache::get('entrar:hash-fixo'));
    }
}
