<?php

namespace Tests\Feature\VerticalConta;

use App\Models\LinkDaConta;
use App\Models\Usuario;
use App\Services\LinkDaContaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Links da conta (DA4). Contrato:
 *   LinkDaContaService::emitir(Usuario, string $finalidade, string $emailDestino): string  (o token em claro)
 *   LinkDaContaService::consumir(string $token, string $finalidade): LinkDaConta
 * Mensagem única para todo link ruim (DomainException): "Este link não vale mais. Peça um novo."
 */
class LinkDaContaTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAGEM = 'Este link não vale mais. Peça um novo.';

    private LinkDaContaService $links;

    private Usuario $carla;

    private Usuario $davi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->links = app(LinkDaContaService::class);
        $this->carla = Usuario::create(['nome' => 'Carla Souza', 'email' => 'carla.souza@exemplo.com.br']);
        $this->davi = Usuario::create(['nome' => 'Davi Rocha', 'email' => 'davi.rocha@exemplo.com.br']);
    }

    private function recusa(string $token, string $finalidade): void
    {
        try {
            $this->links->consumir($token, $finalidade);
            $this->fail('O link deveria ser recusado.');
        } catch (DomainException $e) {
            $this->assertSame(self::MENSAGEM, $e->getMessage());
        }
    }

    public function test_guarda_so_o_sha256_do_token(): void
    {
        $token = $this->links->emitir($this->carla, 'confirmar_email', 'carla.souza@exemplo.com.br');

        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $link = LinkDaConta::firstOrFail();
        $this->assertSame(hash('sha256', $token), $link->token_hash);
        $this->assertSame($this->carla->id, $link->usuario_id);
        $this->assertSame('confirmar_email', $link->finalidade);
        $this->assertSame('carla.souza@exemplo.com.br', $link->email_destino);
        $this->assertDatabaseMissing('links_da_conta', ['token_hash' => $token]);
    }

    public function test_cada_emissao_gera_token_diferente(): void
    {
        $a = $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');
        $b = $this->links->emitir($this->davi, 'redefinir_senha', 'davi.rocha@exemplo.com.br');

        $this->assertNotSame($a, $b);
    }

    public function test_prazos_por_finalidade(): void
    {
        $this->travarAgora();
        $this->links->emitir($this->carla, 'confirmar_email', 'carla.souza@exemplo.com.br');
        $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');
        $this->links->emitir($this->carla, 'trocar_email', 'carla.nova@exemplo.com.br');

        $horas = fn (string $f) => LinkDaConta::where('finalidade', $f)->firstOrFail()->expira_em->diffInHours(now(), true);
        $this->assertEqualsWithDelta(48, $horas('confirmar_email'), 0.01);
        $this->assertEqualsWithDelta(1, $horas('redefinir_senha'), 0.01);
        $this->assertEqualsWithDelta(24, $horas('trocar_email'), 0.01);
    }

    private function travarAgora(): void
    {
        $this->travelTo(now()->startOfSecond());
    }

    public function test_consumir_devolve_o_link_e_marca_usado(): void
    {
        $token = $this->links->emitir($this->davi, 'trocar_email', 'davi.novo@exemplo.com.br');

        $link = $this->links->consumir($token, 'trocar_email');

        $this->assertSame($this->davi->id, $link->usuario_id);
        $this->assertSame('davi.novo@exemplo.com.br', $link->email_destino);
        $this->assertNotNull($link->fresh()->usado_em);
    }

    public function test_uso_unico(): void
    {
        $token = $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');

        $this->links->consumir($token, 'redefinir_senha');
        $this->recusa($token, 'redefinir_senha');
    }

    public function test_vencido_e_recusado_e_continua_sem_uso(): void
    {
        $token = $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');

        $this->travelTo(now()->addHour()->addMinute());

        $this->recusa($token, 'redefinir_senha');
        $this->assertNull(LinkDaConta::firstOrFail()->usado_em);
    }

    public function test_um_link_novo_invalida_o_anterior_da_mesma_finalidade(): void
    {
        $antigo = $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');
        $novo = $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');

        $this->assertNotNull(LinkDaConta::where('token_hash', hash('sha256', $antigo))->firstOrFail()->invalidado_em);
        $this->recusa($antigo, 'redefinir_senha');
        $this->links->consumir($novo, 'redefinir_senha');
    }

    public function test_link_novo_nao_mexe_em_outra_finalidade_nem_em_outra_conta(): void
    {
        $confirmar = $this->links->emitir($this->carla, 'confirmar_email', 'carla.souza@exemplo.com.br');
        $daDavi = $this->links->emitir($this->davi, 'redefinir_senha', 'davi.rocha@exemplo.com.br');
        $this->links->emitir($this->carla, 'redefinir_senha', 'carla.souza@exemplo.com.br');

        $this->links->consumir($confirmar, 'confirmar_email');
        $this->links->consumir($daDavi, 'redefinir_senha');
        $this->addToAssertionCount(1);
    }

    public function test_link_de_outra_finalidade_e_recusado_sem_gastar_o_link(): void
    {
        $token = $this->links->emitir($this->carla, 'confirmar_email', 'carla.souza@exemplo.com.br');

        $this->recusa($token, 'redefinir_senha');
        $this->assertNull(LinkDaConta::firstOrFail()->usado_em);
        $this->links->consumir($token, 'confirmar_email');
    }

    public function test_token_que_nunca_existiu_tem_a_mesma_mensagem(): void
    {
        $this->recusa(bin2hex(random_bytes(32)), 'confirmar_email');
        $this->recusa('', 'confirmar_email');
    }

    public function test_consumo_e_um_update_condicional(): void
    {
        // Simula o "outro uso ao mesmo tempo": a linha já foi usada entre a
        // emissão e a chamada. O serviço não pode seguir.
        $token = $this->links->emitir($this->carla, 'trocar_email', 'carla.nova@exemplo.com.br');
        LinkDaConta::query()->update(['usado_em' => now()]);

        $this->recusa($token, 'trocar_email');
    }
}
