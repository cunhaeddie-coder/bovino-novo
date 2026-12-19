<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\PropostaFreteService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * A exposição HTTP do lado da fazenda (wireframe de 16/09/2026, FR1 e desenho 20). Nenhuma regra de domínio: os Controllers são thin
 * wrappers sobre os Services. Pacote 6: o pedido vem completo, a contratação direta e a lista de motoristas saíram (FM1 = A).
 */
class FreteLogisticaHttpTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;

        $administrador = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true]);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete($administrador->id, 10.0);
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function pedido(string $chave, array $troca = []): array
    {
        return ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave] + $this->pedidoDeFrete($troca);
    }

    public function test_solicitar_ordem_de_frete_via_http_retorna_201(): void
    {
        $resposta = $this->auth()->postJson('/api/ordens-frete', $this->pedido('frete-http-1'));

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('ordem_frete.status', 'aguardando_lance');
        $resposta->assertJsonPath('ordem_frete.cabecas', 38);
        $resposta->assertJsonPath('ordem_frete.destino.nome', 'Frigorífico Pantanal');
    }

    public function test_pedido_sem_os_campos_obrigatorios_e_recusado_e_nada_nasce(): void
    {
        $this->auth()->postJson('/api/ordens-frete', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frete-http-vazio'])->assertStatus(422);

        $this->assertDatabaseCount('ordens_frete', 0);
    }

    public function test_aceitar_proposta_via_http(): void
    {
        $motorista = $this->motoristaAprovado();
        $ordemId = $this->auth()->postJson('/api/ordens-frete', $this->pedido('frete-http-3'))->json('ordem_frete.id');
        $propostaId = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordemId, 800, 'lance-http-3')['proposta']->id;

        $resposta = $this->auth()->postJson("/api/ordens-frete/{$ordemId}/aceitar-proposta", [
            'proposta_id' => $propostaId,
            'vencimento' => '2026-12-31',
        ]);

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('ordem_frete.status', 'aceita');
        $resposta->assertJsonPath('reenvio_detectado', false);
    }

    public function test_cancelar_ordem_de_frete_via_http(): void
    {
        $ordemId = $this->auth()->postJson('/api/ordens-frete', $this->pedido('frete-http-4'))->json('ordem_frete.id');

        $resposta = $this->auth()->postJson("/api/ordens-frete/{$ordemId}/cancelar");

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('ordem_frete.status', 'cancelada');
    }

    public function test_concluir_com_o_dia_feito_em(): void
    {
        $ordem = $this->freteContratado(Usuario::where('email', 'jose@fazenda.com')->value('id'), $this->fazenda, $this->motoristaAprovado(), 4900.00, 'frete-http-5');
        $dia = HojeDaFazenda::de($this->fazenda)->data();

        $resposta = $this->auth()->postJson("/api/ordens-frete/{$ordem->id}/concluir", ['data' => $dia]);

        $resposta->assertOk();
        $resposta->assertJsonPath('ordem_frete.status', 'concluida');
        $resposta->assertJsonPath('ordem_frete.feito.dia', $dia);
    }

    public function test_a_contratacao_direta_e_a_lista_de_motoristas_sairam_fm1(): void
    {
        $motorista = $this->motoristaAprovado();

        $this->auth()->postJson('/api/ordens-frete/contratar-direto', [
            'fazenda_id' => $this->fazenda, 'motorista_id' => $motorista->id, 'valor_frete' => 1000, 'vencimento' => '2026-12-31', 'chave_idempotencia' => 'direto',
        ])->assertStatus(404);
        $this->auth()->getJson('/api/motoristas')->assertStatus(404);
    }

    public function test_solicitar_ordem_sem_token_retorna_401(): void
    {
        $this->postJson('/api/ordens-frete', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }
}
