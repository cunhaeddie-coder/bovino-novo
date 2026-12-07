<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA5: atrás da Cloudflare, o endereço real vem de CF-Connecting-IP, mas só
 * quando o REMOTE_ADDR é de uma faixa da Cloudflare. De outro endereço o
 * cabeçalho é ignorado.
 */
class EnderecoRealTest extends TestCase
{
    use RefreshDatabase;

    private const CLOUDFLARE = '173.245.48.1';

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
    }

    private function tentar(string $remoto, ?string $real, string $email = 'jose@fazenda.com')
    {
        $t = $this->withServerVariables(['REMOTE_ADDR' => $remoto])
            ->withHeader('Origin', 'https://homolog.bovino.agr.br');
        if ($real !== null) {
            $t = $t->withHeader('CF-Connecting-IP', $real);
        }

        return $t->postJson('/api/auth/login', ['identificador' => $email, 'senha' => 'errada']);
    }

    public function test_dois_enderecos_reais_atras_da_cloudflare_nao_dividem_o_limite(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->tentar(self::CLOUDFLARE, '203.0.113.10')->assertStatus(422);
        }
        $this->tentar(self::CLOUDFLARE, '203.0.113.10')->assertStatus(429);

        $this->tentar(self::CLOUDFLARE, '203.0.113.20')->assertStatus(422);
    }

    public function test_o_mesmo_endereco_real_divide_o_limite_mesmo_por_pontos_diferentes_da_cloudflare(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->tentar(self::CLOUDFLARE, '203.0.113.10')->assertStatus(422);
        }

        $this->tentar('104.16.0.7', '203.0.113.10')->assertStatus(429);
    }

    public function test_de_endereco_comum_o_cabecalho_e_ignorado(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->tentar('198.51.100.9', '203.0.113.'.$i)->assertStatus(422);
        }

        // cabeçalho forjado diferente a cada vez não escapa do limite
        $this->tentar('198.51.100.9', '203.0.113.99')->assertStatus(429);
    }

    public function test_o_ip_da_requisicao_vira_o_endereco_real(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::CLOUDFLARE])
            ->withHeader('CF-Connecting-IP', '203.0.113.55')
            ->getJson('/api/auth/csrf');

        $this->assertSame('203.0.113.55', request()->ip());
    }

    public function test_ip_da_requisicao_de_endereco_comum_ignora_o_cabecalho(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeader('CF-Connecting-IP', '203.0.113.55')
            ->getJson('/api/auth/csrf');

        $this->assertSame('198.51.100.9', request()->ip());
    }
}
