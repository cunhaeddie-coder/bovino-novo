<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA5: 10 senhas erradas no mesmo e-mail travam por 15 minutos, com ou sem
 * conta. Cada tentativa vem de um endereço diferente para o limite de
 * 5 por minuto (e-mail + endereço) não aparecer antes da trava.
 */
class TravaDeEntradaTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        app(AuthService::class)->registrar('Maria', 'maria@fazenda.com', null, 'senha123');
    }

    private function tentar(string $email, string $senha = 'errada')
    {
        $this->n++;

        return $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($this->n % 250 + 1)])
            ->withHeader('Origin', 'https://homolog.bovino.agr.br')
            ->postJson('/api/auth/login', ['identificador' => $email, 'senha' => $senha]);
    }

    private function errar(string $email, int $vezes): void
    {
        for ($i = 0; $i < $vezes; $i++) {
            $this->tentar($email)->assertStatus(422);
        }
    }

    public function test_decima_primeira_tentativa_e_recusada_ate_com_a_senha_certa(): void
    {
        $this->errar('jose@fazenda.com', 10);

        $r = $this->tentar('jose@fazenda.com', 'senha123');

        $r->assertStatus(429);
        $this->assertSame(
            'Muitas tentativas com este e-mail. Espere 15 minutos ou use "Esqueci minha senha".',
            $r->json('mensagem'),
        );
    }

    public function test_outro_email_segue_livre(): void
    {
        $this->errar('jose@fazenda.com', 10);

        $this->tentar('maria@fazenda.com', 'senha123')->assertStatus(200);
    }

    public function test_vale_para_email_sem_conta_com_a_mesma_mensagem(): void
    {
        $this->errar('ninguem@fazenda.com', 10);

        $r = $this->tentar('ninguem@fazenda.com');

        $r->assertStatus(429);
        $this->assertStringStartsWith('Muitas tentativas com este e-mail.', $r->json('mensagem'));
    }

    public function test_maiuscula_e_espaco_contam_como_o_mesmo_email(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->tentar($i % 2 ? ' JOSE@fazenda.com ' : 'jose@fazenda.com')->assertStatus(422);
        }

        $this->tentar('jose@fazenda.com', 'senha123')->assertStatus(429);
    }

    public function test_acaba_depois_de_15_minutos(): void
    {
        $this->errar('jose@fazenda.com', 10);
        $this->tentar('jose@fazenda.com', 'senha123')->assertStatus(429);

        $this->travel(15)->minutes();
        $this->travel(5)->seconds();

        $this->tentar('jose@fazenda.com', 'senha123')->assertStatus(200);
    }

    public function test_entrar_certo_nao_zera_a_trava(): void
    {
        $this->errar('jose@fazenda.com', 9);
        $this->tentar('jose@fazenda.com', 'senha123')->assertStatus(200);
        // a certa devolveu a reserva, mas as 9 erradas seguem contando: a 10ª errada cabe, a 11ª não
        $this->tentar('jose@fazenda.com')->assertStatus(422);
        $this->tentar('jose@fazenda.com', 'senha123')->assertStatus(429);
    }
}
