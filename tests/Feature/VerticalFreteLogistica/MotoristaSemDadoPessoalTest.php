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
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * A9 (conferência de 30/11/2026), com a FM4 = A (19/12/2026): a leitura do pedido devolve do motorista só o nome e a placa no lance, e o
 * telefone do cadastro depois de contratar. Nunca o e-mail da conta, o celular da conta, o CPF nem a CNH.
 */
class MotoristaSemDadoPessoalTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $donoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->donoId = $usuario->id;
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $admin = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true]);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($admin->id, 10.0);
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** Um motorista aprovado com dados que não se confundem com nenhum outro texto da resposta. */
    private function motorista(string $nome, string $email, string $celular, string $cnh, string $cpf, string $telefone, string $placa): Motorista
    {
        $motorista = $this->motoristaAprovado($nome);
        $motorista->usuario->forceFill(['email' => $email, 'celular' => $celular])->save();
        $motorista->forceFill(['cnh' => $cnh, 'documento' => $cpf, 'telefone' => $telefone, 'placa' => $placa])->save();

        return $motorista->fresh();
    }

    private function semDadoPessoal(string $corpo): void
    {
        foreach (['mariana.t@frota.com', '65988776655', '99887766551', '52998224725', 'rogerio.s@frota.com', '65977665544', '55667788992', '11144477735'] as $dado) {
            $this->assertStringNotContainsString($dado, $corpo);
        }
        foreach (['"email"', '"celular"', '"documento"', '"cnh"'] as $campo) {
            $this->assertStringNotContainsString($campo, $corpo);
        }
    }

    public function test_a_fazenda_ve_no_lance_o_nome_e_a_placa_e_depois_de_contratar_o_telefone(): void
    {
        $mariana = $this->motorista('Mariana Torres', 'mariana.t@frota.com', '65988776655', '99887766551', '52998224725', '6732215588', 'MNT4F21');
        $rogerio = $this->motorista('Rogério Sá', 'rogerio.s@frota.com', '65977665544', '55667788992', '11144477735', '6733336677', 'RGS9A88');

        $ordemA = $this->pedirFrete($this->donoId, $this->fazenda, 'fr-a9-1')->id;
        $ordemB = $this->pedirFrete($this->donoId, $this->fazenda, 'fr-a9-2', ['cabecas' => 22, 'sexo' => 'femea', 'categoria' => 'jovem'])->id;
        $lanceMariana = app(PropostaFreteService::class)->darLance($mariana->usuario_id, $ordemA, 910.00, 'l-1')['proposta'];
        $lanceRogerio = app(PropostaFreteService::class)->darLance($rogerio->usuario_id, $ordemB, 1450.00, 'l-2')['proposta'];

        // Antes de contratar: o nome e a placa, e nenhum telefone.
        $r = $this->auth()->getJson("/api/ordens-frete?fazenda_id={$this->fazenda}");
        $r->assertOk();
        $r->assertJsonPath('ordens_frete.1.lances.0.motorista.nome', 'Mariana Torres');
        $r->assertJsonPath('ordens_frete.1.lances.0.motorista.placa', 'MNT4F21');
        $r->assertJsonPath('ordens_frete.0.lances.0.motorista.nome', 'Rogério Sá');
        $r->assertJsonPath('ordens_frete.0.contratado', null);
        $this->assertStringNotContainsString('6732215588', $r->getContent());
        $this->assertStringNotContainsString('6733336677', $r->getContent());
        $this->semDadoPessoal($r->getContent());

        // Depois de contratar o Rogério: o telefone dele no pedido contratado, e só dele.
        $this->auth()->postJson("/api/ordens-frete/{$ordemB}/aceitar-proposta", ['proposta_id' => $lanceRogerio->id, 'vencimento' => '2026-12-30'])->assertOk();
        $r = $this->auth()->getJson("/api/ordens-frete?fazenda_id={$this->fazenda}");
        $r->assertJsonPath('ordens_frete.0.contratado.nome', 'Rogério Sá');
        $r->assertJsonPath('ordens_frete.0.contratado.placa', 'RGS9A88');
        $r->assertJsonPath('ordens_frete.0.contratado.telefone', '6733336677');
        $this->assertStringNotContainsString('6732215588', $r->getContent(), 'o telefone de quem só deu lance não vai');
        $this->semDadoPessoal($r->getContent());
        $this->assertNotNull($lanceMariana->id);
    }
}
