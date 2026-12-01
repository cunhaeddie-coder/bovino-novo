<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A9 (conferência de 30/11/2026): as listas de motoristas e de ordens de
 * frete devolvem do motorista só o nome — nunca e-mail, celular nem CNH.
 */
class MotoristaSemDadoPessoalTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = $this->postJson('/api/auth/login', ['identificador' => 'jose@fazenda.com', 'senha' => 'senha123'])->json('token');
        $admin = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true]);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($admin->id, 10.0);
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function motorista(string $nome, string $email, string $celular, string $cnh): Motorista
    {
        $u = Usuario::create(['nome' => $nome, 'email' => $email, 'celular' => $celular]);

        return Motorista::create(['usuario_id' => $u->id, 'documento' => $cnh, 'status' => 'aprovado', 'aprovado_em' => now()]);
    }

    private function semDadoPessoal(string $corpo): void
    {
        foreach (['mariana.t@frota.com', '65988776655', 'CNH 998877', 'rogerio.s@frota.com', '65977665544', 'CNH 556677'] as $dado) {
            $this->assertStringNotContainsString($dado, $corpo);
        }
        foreach (['"email"', '"celular"', '"documento"'] as $campo) {
            $this->assertStringNotContainsString($campo, $corpo);
        }
    }

    public function test_lista_de_motoristas_so_traz_o_nome(): void
    {
        $this->motorista('Mariana Torres', 'mariana.t@frota.com', '65988776655', 'CNH 998877');

        $r = $this->auth()->getJson('/api/motoristas');
        $r->assertOk();
        $r->assertJsonPath('motoristas.0.usuario.nome', 'Mariana Torres');
        $this->semDadoPessoal($r->getContent());
    }

    public function test_lista_de_ordens_de_frete_so_traz_o_nome_do_motorista_da_proposta_e_do_contratado(): void
    {
        $mariana = $this->motorista('Mariana Torres', 'mariana.t@frota.com', '65988776655', 'CNH 998877');
        $rogerio = $this->motorista('Rogério Sá', 'rogerio.s@frota.com', '65977665544', 'CNH 556677');

        $ordemId = $this->auth()->postJson('/api/ordens-frete', [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'fr-a9-1',
        ])->json('ordem_frete.id');
        app(PropostaFreteService::class)->darLance($mariana->usuario_id, $ordemId, 910.00);

        $this->auth()->postJson('/api/ordens-frete/contratar-direto', [
            'fazenda_id' => $this->fazenda, 'motorista_id' => $rogerio->id, 'valor_frete' => 1450.00,
            'vencimento' => '2026-12-20', 'chave_idempotencia' => 'fr-a9-2',
        ])->assertCreated();

        $r = $this->auth()->getJson("/api/ordens-frete?fazenda_id={$this->fazenda}");
        $r->assertOk();
        $r->assertJsonPath('ordens_frete.0.motorista.usuario.nome', 'Rogério Sá');
        $r->assertJsonPath('ordens_frete.1.propostas.0.motorista.usuario.nome', 'Mariana Torres');
        $this->semDadoPessoal($r->getContent());
    }
}
