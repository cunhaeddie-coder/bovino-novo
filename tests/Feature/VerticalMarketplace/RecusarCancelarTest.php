<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\NegociacaoService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Etapa 1b (SCHEMA-CONTRATO-MARKETPLACE.md §11): recusar, cancelar e a
 * resposta 409 da 2ª confirmação que cancelou.
 */
class RecusarCancelarTest extends TestCase
{
    use RefreshDatabase;

    private int $vendedora;

    private int $compradora;

    private int $joao;

    private int $maria;

    private string $tokenJoao = '';

    private string $tokenMaria = '';

    private Animal $animal;

    private Anuncio $anuncio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendedora = $this->fazenda('Fazenda Aurora');
        $this->compradora = $this->fazenda('Sítio Horizonte');
        $this->joao = $this->dono('João', 'joao@x.com', $this->vendedora, $this->tokenJoao);
        $this->maria = $this->dono('Maria', 'maria@x.com', $this->compradora, $this->tokenMaria);

        $this->animal = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 612.34, 'status' => 'ativo']);
        $this->anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => 1987.65, 'status' => 'ativo', 'publicado_em' => now()]);
        $this->anuncio->animais()->attach($this->animal->id);
    }

    private function fazenda(string $nome): int
    {
        $id = Fazenda::create(['nome' => $nome])->id;
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $id)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return $id;
    }

    private function dono(string $nome, string $email, int $fazenda, ?string &$token): int
    {
        $usuario = app(AuthService::class)->registrar($nome, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return $usuario->id;
    }

    private function como(string $token): self
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function proposta(string $chave = 'p1', float $preco = 1850.40): Negociacao
    {
        return app(NegociacaoService::class)->propor($this->maria, $this->anuncio->id, $this->compradora, $preco, $chave)['negociacao'];
    }

    // ---- domínio -------------------------------------------------------

    public function test_vendedor_recusa_proposta_e_e_idempotente(): void
    {
        $n = $this->proposta();
        $servico = app(NegociacaoService::class);

        $r = $servico->recusar($this->joao, $n->id);

        $this->assertFalse($r['reenvio_detectado']);
        $fresca = $n->fresh();
        $this->assertSame('recusada', $fresca->status);
        $this->assertNotNull($fresca->recusada_em);
        $this->assertSame(1, EventoDominio::where('tipo', 'negociacao_recusada')->count());
        $this->assertSame('ativo', $this->anuncio->fresh()->status, 'o_anuncio_continua_no_ar');

        $reenvio = $servico->recusar($this->joao, $n->id);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame(1, EventoDominio::where('tipo', 'negociacao_recusada')->count());
    }

    public function test_so_o_vendedor_recusa_e_so_a_partir_de_proposta(): void
    {
        $n = $this->proposta();
        $servico = app(NegociacaoService::class);

        try {
            $servico->recusar($this->maria, $n->id);
            $this->fail('comprador não recusa');
        } catch (DomainException) {
        }
        $this->assertSame('proposta', $n->fresh()->status);

        $servico->aceitar($this->joao, $n->id);
        $this->expectException(DomainException::class);
        $servico->recusar($this->joao, $n->id);
    }

    public function test_cada_lado_cancela_a_partir_de_proposta_e_de_aceita(): void
    {
        $servico = app(NegociacaoService::class);

        $daProposta = $this->proposta('c1');
        $servico->cancelar($this->maria, $daProposta->id, 'desisti da compra');
        $fresca = $daProposta->fresh();
        $this->assertSame('cancelada', $fresca->status);
        $this->assertSame($this->compradora, (int) $fresca->cancelada_por_fazenda_id);
        $this->assertSame('desisti da compra', $fresca->motivo_cancelamento);
        $this->assertNotNull($fresca->cancelada_em);

        $daAceita = $this->proposta('c2', 1700.15);
        $servico->aceitar($this->joao, $daAceita->id);
        $servico->cancelar($this->joao, $daAceita->id);
        $fresca = $daAceita->fresh();
        $this->assertSame('cancelada', $fresca->status);
        $this->assertSame($this->vendedora, (int) $fresca->cancelada_por_fazenda_id);
        $this->assertNotEmpty($fresca->motivo_cancelamento);
        $this->assertSame(2, EventoDominio::where('tipo', 'negociacao_cancelada')->count());
        $this->assertSame(0, Venda::count());
    }

    public function test_cancelar_e_idempotente_e_nao_vale_depois_de_concluida_ou_recusada(): void
    {
        $servico = app(NegociacaoService::class);
        $n = $this->proposta('i1');
        $servico->cancelar($this->maria, $n->id);
        $reenvio = $servico->cancelar($this->maria, $n->id);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame(1, EventoDominio::where('tipo', 'negociacao_cancelada')->count());

        $recusada = $this->proposta('i2', 1500.77);
        $servico->recusar($this->joao, $recusada->id);
        try {
            $servico->cancelar($this->maria, $recusada->id);
            $this->fail('recusada é terminal');
        } catch (DomainException) {
        }

        $concluida = $this->proposta('i3', 1600.88);
        $servico->aceitar($this->joao, $concluida->id);
        $servico->confirmarVendedor($this->joao, $concluida->id);
        $servico->confirmarComprador($this->maria, $concluida->id);
        $this->expectException(DomainException::class);
        $servico->cancelar($this->maria, $concluida->id);
    }

    public function test_quem_nao_e_de_nenhum_lado_nao_cancela(): void
    {
        $n = $this->proposta();
        $estranha = $this->fazenda('Fazenda Estranha');
        $pedro = $this->dono('Pedro', 'pedro@x.com', $estranha, $token);

        $this->expectException(DomainException::class);
        app(NegociacaoService::class)->cancelar($pedro, $n->id);
    }

    public function test_depois_de_cancelada_a_confirmacao_nao_vale(): void
    {
        $servico = app(NegociacaoService::class);
        $n = $this->proposta();
        $servico->aceitar($this->joao, $n->id);
        $servico->cancelar($this->maria, $n->id);

        $this->expectException(DomainException::class);
        $servico->confirmarVendedor($this->joao, $n->id);
    }

    // ---- rotas ---------------------------------------------------------

    public function test_rota_recusar_e_cancelar(): void
    {
        $recusada = $this->proposta('h1');
        $this->como($this->tokenJoao)->postJson("/api/negociacoes/{$recusada->id}/recusar")
            ->assertOk()->assertJsonPath('negociacao.status', 'recusada')->assertJsonPath('reenvio_detectado', false);
        $this->como($this->tokenJoao)->postJson("/api/negociacoes/{$recusada->id}/recusar")
            ->assertOk()->assertJsonPath('reenvio_detectado', true);

        $cancelada = $this->proposta('h2', 1400.20);
        $this->como($this->tokenMaria)->postJson("/api/negociacoes/{$cancelada->id}/cancelar", ['motivo' => 'achei mais barato'])
            ->assertOk()
            ->assertJsonPath('negociacao.status', 'cancelada')
            ->assertJsonPath('negociacao.motivo_cancelamento', 'achei mais barato');

        // regra de negócio recusada vira 422 com a mensagem
        $this->como($this->tokenJoao)->postJson("/api/negociacoes/{$cancelada->id}/recusar")->assertStatus(422);
        $this->como($this->tokenMaria)->postJson("/api/negociacoes/{$recusada->id}/recusar")->assertStatus(422);
    }

    public function test_rota_confirmar_responde_409_quando_a_2a_confirmacao_cancelou(): void
    {
        $n = $this->proposta('h3', 1900.99);
        $this->como($this->tokenJoao)->postJson("/api/negociacoes/{$n->id}/aceitar")->assertOk();
        $this->como($this->tokenMaria)->postJson("/api/negociacoes/{$n->id}/confirmar-comprador")
            ->assertOk()->assertJsonPath('negociacao.status', 'aceita');

        app(VendaService::class)->registrar($this->joao, $this->vendedora, [$this->animal->id], 1111.11, '2026-11-25 09:00:00', 'direta-h3');

        $r = $this->como($this->tokenJoao)->postJson("/api/negociacoes/{$n->id}/confirmar-vendedor");

        $r->assertStatus(409);
        $r->assertJsonPath('negociacao.status', 'cancelada');
        $this->assertStringContainsString('saíram do rebanho', $r->json('mensagem'));
        $this->assertSame('cancelada', $n->fresh()->status, 'a_transacao_gravou_o_cancelamento');
    }
}
