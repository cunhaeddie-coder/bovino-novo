<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Kyc;
use App\Models\Lancamento;
use App\Models\Motorista;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\MotoristaService;
use App\Services\OutboxService;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A4 (conferência de 30/11/2026, decisão do produtor "no aceite, com
 * vencimento"): o frete contratado, direto ou por proposta, nasce como conta
 * a pagar com o vencimento informado; liquidada, chega à Carteira.
 */
class FreteContaAPagarTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $titular = Titular::create(['documento' => '11144477735', 'tipo_documento' => 'cpf']);
        Fazenda::whereKey($this->fazenda)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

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

    private function motoristaAprovado(): Motorista
    {
        $admin = Usuario::where('eh_administrador', true)->firstOrFail();
        $m = app(MotoristaService::class)->cadastrar(Usuario::create(['nome' => 'Carlos'])->id, 'CNH 1');

        return app(MotoristaService::class)->aprovar($admin->id, $m->id);
    }

    public function test_contratar_direto_cria_parcela_pendente_com_o_vencimento_informado(): void
    {
        $motorista = $this->motoristaAprovado();

        $this->auth()->postJson('/api/ordens-frete/contratar-direto', [
            'fazenda_id' => $this->fazenda, 'motorista_id' => $motorista->id, 'valor_frete' => 1237.50,
            'vencimento' => '2026-12-15', 'chave_idempotencia' => 'fr-a4-1',
        ])->assertCreated();

        $obrigacao = ObrigacaoFinanceira::whereNotNull('ordem_frete_id')->sole();
        $forma = FormaPagamento::where('obrigacao_financeira_id', $obrigacao->id)->sole();
        $this->assertSame('dinheiro', $forma->unidade);
        $this->assertSame('1237.50', number_format((float) $forma->valor, 2, '.', ''));
        $this->assertSame('2026-12-15', $forma->vencimento->toDateString());
        $this->assertNull($forma->pago_em);
        $this->assertStringStartsWith('Frete #', $forma->nome);

        $pendentes = $this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}&status=pendente")->json('formas_pagamento');
        $this->assertCount(1, $pendentes);
    }

    public function test_aceitar_proposta_cria_parcela_pendente_e_liquidada_chega_a_carteira(): void
    {
        $motorista = $this->motoristaAprovado();
        $ordemId = $this->auth()->postJson('/api/ordens-frete', [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'fr-a4-2',
        ])->json('ordem_frete.id');
        $propostaId = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordemId, 860.00)->id;

        $this->auth()->postJson("/api/ordens-frete/{$ordemId}/aceitar-proposta", [
            'proposta_id' => $propostaId, 'vencimento' => '2027-01-10',
        ])->assertOk();

        $forma = FormaPagamento::sole();
        $this->assertSame('860.00', number_format((float) $forma->valor, 2, '.', ''));
        $this->assertSame('2027-01-10', $forma->vencimento->toDateString());
        $this->assertNull($forma->pago_em);

        $this->auth()->postJson("/api/formas-pagamento/{$forma->id}/liquidar")->assertOk();
        $this->assertNotNull($forma->fresh()->pago_em);

        app(OutboxService::class)->processarPendentes();
        $lancamento = Lancamento::where('forma_pagamento_id', $forma->id)->sole();
        $this->assertSame('saida', $lancamento->tipo);
        $this->assertSame('860.00', number_format((float) $lancamento->valor, 2, '.', ''));
    }

    public function test_sem_vencimento_as_duas_rotas_recusam_e_nada_nasce(): void
    {
        $motorista = $this->motoristaAprovado();

        $this->auth()->postJson('/api/ordens-frete/contratar-direto', [
            'fazenda_id' => $this->fazenda, 'motorista_id' => $motorista->id, 'valor_frete' => 1237.50,
            'chave_idempotencia' => 'fr-a4-3',
        ])->assertStatus(422);

        $ordemId = $this->auth()->postJson('/api/ordens-frete', [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'fr-a4-4',
        ])->json('ordem_frete.id');
        $propostaId = app(PropostaFreteService::class)->darLance($motorista->usuario_id, $ordemId, 860.00)->id;
        $this->auth()->postJson("/api/ordens-frete/{$ordemId}/aceitar-proposta", ['proposta_id' => $propostaId])
            ->assertStatus(422);

        $this->assertSame(0, ObrigacaoFinanceira::whereNotNull('ordem_frete_id')->count());
        $this->assertSame(0, FormaPagamento::count());
        $this->assertSame('aguardando_lance', OrdemFrete::findOrFail($ordemId)->status);
    }
}
