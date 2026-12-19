<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\ComissaoPlataforma;
use App\Models\EventoConta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\PropostaFrete;
use App\Models\Usuario;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\MotoristaService;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 22 (Frete/Logística) — nasce de
 * VERTICAL-FRETE-LOGISTICA.md e SCHEMA-CONTRATO-FRETE-LOGISTICA.md.
 * Reproduz LAB-FA-027 (leilão) e LAB-FA-029 (comissão, mecanismo sólido). Pacote 6: todo frete nasce de um pedido (FM1 = A), e o
 * motorista se cadastra sozinho e a agência aprova (DE15).
 */
class FreteDominioTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private MotoristaService $motoristas;

    private OrdemFreteService $ordens;

    private PropostaFreteService $propostas;

    private ConfiguracaoPlataformaService $config;

    private int $fazendaId;

    private int $usuarioId;

    private int $administradorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->motoristas = app(MotoristaService::class);
        $this->ordens = app(OrdemFreteService::class);
        $this->propostas = app(PropostaFreteService::class);
        $this->config = app(ConfiguracaoPlataformaService::class);

        $this->fazendaId = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->usuarioId = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $this->fazendaId, 'papel' => 'dono']);
        $this->administradorId = Usuario::create(['nome' => 'Admin', 'eh_administrador' => true])->id;
    }

    private function criarMotoristaAprovado(): Motorista
    {
        return $this->motoristaAprovado();
    }

    // ── MotoristaService ────────────────────────────────────────────────

    public function test_motorista_nasce_pendente(): void
    {
        $motorista = $this->motoristaPendente();

        $this->assertSame('pendente', $motorista->status);
    }

    public function test_aprovar_motorista_grava_status_sem_administrador_e_o_historico_pela_agencia(): void
    {
        $motorista = $this->motoristaPendente();

        $aprovado = $this->motoristas->aprovar($motorista->id);

        $this->assertSame('aprovado', $aprovado->status);
        $this->assertNull($aprovado->aprovado_por);
        $this->assertNotNull($aprovado->aprovado_em);
        $evento = EventoConta::where('usuario_id', $motorista->usuario_id)->where('tipo', 'motorista_aprovado')->sole();
        $this->assertNull($evento->autor_id, 'pela agência');
    }

    public function test_reprovar_motorista_muda_status_e_guarda_o_motivo(): void
    {
        $motorista = $this->motoristaPendente();

        $reprovado = $this->motoristas->reprovar($motorista->id, 'O número da CNH não confere.');

        $this->assertSame('reprovado', $reprovado->status);
        $this->assertSame('O número da CNH não confere.', $reprovado->motivo_reprovacao);
    }

    // ── ConfiguracaoPlataformaService ───────────────────────────────────

    public function test_percentual_comissao_frete_comeca_em_10_por_cento(): void
    {
        $this->assertSame(10.0, $this->config->percentualComissaoFrete());
    }

    public function test_definir_comissao_exige_administrador(): void
    {
        $this->expectException(DomainException::class);
        $this->config->definirComissaoFrete($this->usuarioId, 15);
    }

    public function test_definir_comissao_recusa_percentual_fora_do_intervalo(): void
    {
        $this->expectException(DomainException::class);
        $this->config->definirComissaoFrete($this->administradorId, 0);
    }

    public function test_definir_comissao_muda_o_percentual_vigente(): void
    {
        $this->config->definirComissaoFrete($this->administradorId, 7.5);

        $this->assertSame(7.5, $this->config->percentualComissaoFrete());
    }

    // ── OrdemFreteService — solicitar / leilão ──────────────────────────

    private function pedir(string $chave, array $troca = []): OrdemFrete
    {
        return $this->pedirFrete($this->usuarioId, $this->fazendaId, $chave, $troca);
    }

    private function lance(Motorista $motorista, OrdemFrete $ordem, float $valor, ?string $chave = null): PropostaFrete
    {
        return $this->propostas->darLance($motorista->usuario_id, $ordem->id, $valor, $chave ?? 'lance-'.uniqid())['proposta'];
    }

    public function test_solicitar_cria_ordem_aguardando_lance(): void
    {
        $resultado = $this->ordens->solicitar($this->usuarioId, $this->fazendaId, 'ordem-1', $this->pedidoDeFrete());

        $this->assertFalse($resultado['reenvio_detectado']);
        $this->assertSame('aguardando_lance', $resultado['ordem_frete']->status);
    }

    public function test_solicitar_e_idempotente_por_chave(): void
    {
        $r1 = $this->ordens->solicitar($this->usuarioId, $this->fazendaId, 'ordem-dup', $this->pedidoDeFrete());
        $r2 = $this->ordens->solicitar($this->usuarioId, $this->fazendaId, 'ordem-dup', $this->pedidoDeFrete());

        $this->assertFalse($r1['reenvio_detectado']);
        $this->assertTrue($r2['reenvio_detectado']);
        $this->assertSame($r1['ordem_frete']->id, $r2['ordem_frete']->id);
        $this->assertSame(1, OrdemFrete::count());
    }

    public function test_solicitar_chave_vazia_e_recusada(): void
    {
        $this->expectException(DomainException::class);
        $this->ordens->solicitar($this->usuarioId, $this->fazendaId, '', $this->pedidoDeFrete());
    }

    public function test_solicitar_sem_relacao_com_fazenda_e_recusado(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra']);

        $this->expectException(DomainException::class);
        $this->ordens->solicitar($this->usuarioId, $outraFazenda->id, 'ordem-x', $this->pedidoDeFrete());
    }

    // ── PropostaFreteService — leilão ────────────────────────────────────

    public function test_dar_lance_exige_motorista_aprovado_inv042(): void
    {
        $ordem = $this->pedir('ordem-lance');
        $pendente = $this->motoristaPendente(); // nunca aprovado

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Seu cadastro de motorista ainda não foi aprovado.');
        $this->propostas->darLance($pendente->usuario_id, $ordem->id, 5000, 'lance-pendente');
    }

    public function test_dar_lance_so_funciona_em_ordem_aguardando_lance(): void
    {
        $motorista = $this->criarMotoristaAprovado();
        $ordem = $this->freteContratado($this->usuarioId, $this->fazendaId, $motorista, 3000, 'ordem-ja-aceita');

        $outroMotorista = $this->criarMotoristaAprovado();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Este pedido não está mais aberto.');
        $this->propostas->darLance($outroMotorista->usuario_id, $ordem->id, 2500, 'lance-tarde');
    }

    public function test_aceitar_proposta_grava_motorista_e_valor_na_ordem(): void
    {
        $ordem = $this->pedir('ordem-aceite');
        $motorista = $this->criarMotoristaAprovado();
        $proposta = $this->lance($motorista, $ordem, 4200);

        $resultado = $this->propostas->aceitarProposta($this->usuarioId, $ordem->id, $proposta->id, '2026-12-31');

        $this->assertSame('aceita', $resultado['ordem_frete']->status);
        $this->assertSame($motorista->id, $resultado['ordem_frete']->motorista_id);
        $this->assertEqualsWithDelta(4200.0, (float) $resultado['ordem_frete']->valor_frete, 0.01);
        $this->assertNotNull($resultado['ordem_frete']->aceita_em);
    }

    public function test_aceitar_proposta_recusa_as_demais_propostas_pendentes(): void
    {
        $ordem = $this->pedir('ordem-varias-propostas');
        $m1 = $this->criarMotoristaAprovado();
        $m2 = $this->criarMotoristaAprovado();
        $p1 = $this->lance($m1, $ordem, 4000);
        $p2 = $this->lance($m2, $ordem, 3800);

        $this->propostas->aceitarProposta($this->usuarioId, $ordem->id, $p1->id, '2026-12-31');

        $this->assertSame('recusada', $p2->fresh()->status);
    }

    public function test_aceitar_proposta_cria_obrigacao_financeira_e_comissao(): void
    {
        $ordem = $this->pedir('ordem-financeiro');
        $motorista = $this->criarMotoristaAprovado();
        $proposta = $this->lance($motorista, $ordem, 5000);

        $resultado = $this->propostas->aceitarProposta($this->usuarioId, $ordem->id, $proposta->id, '2026-12-31');

        $obrigacao = ObrigacaoFinanceira::where('ordem_frete_id', $resultado['ordem_frete']->id)->first();
        $this->assertNotNull($obrigacao);
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $this->assertEqualsWithDelta(5000.0, (float) $obrigacao->valor, 0.01);

        $comissao = ComissaoPlataforma::where('ordem_frete_id', $resultado['ordem_frete']->id)->first();
        $this->assertNotNull($comissao);
        $this->assertEqualsWithDelta(500.0, (float) $comissao->valor_comissao, 0.01, '10% de 5000');
        $this->assertEqualsWithDelta(10.0, (float) $comissao->percentual_aplicado, 0.01);

        $evento = EventoDominio::where('tipo', 'ordem_frete_aceita')->where('fazenda_id', $this->fazendaId)->first();
        $this->assertNotNull($evento);
    }

    /** INV-043 — editar a comissão global não recalcula uma ComissaoPlataforma já congelada. */
    public function test_editar_comissao_global_nao_afeta_ordem_ja_aceita_inv043(): void
    {
        $ordem = $this->freteContratado($this->usuarioId, $this->fazendaId, $this->criarMotoristaAprovado(), 1000, 'ordem-congelada');

        $this->config->definirComissaoFrete($this->administradorId, 25); // muda de 10% pra 25%

        $comissao = ComissaoPlataforma::where('ordem_frete_id', $ordem->id)->first();
        $this->assertEqualsWithDelta(10.0, (float) $comissao->percentual_aplicado, 0.01, 'percentual continua congelado em 10, nunca recalculado pra 25');
    }

    // ── OrdemFreteService — cancelamento (INV-044) e conclusão ──────────

    public function test_cancelar_ordem_aguardando_lance_funciona(): void
    {
        $ordem = $this->pedir('ordem-cancelar');

        $resultado = $this->ordens->cancelar($this->usuarioId, $ordem->id);

        $this->assertSame('cancelada', $resultado['ordem_frete']->status);
        $this->assertNotNull($resultado['ordem_frete']->cancelada_em);
    }

    public function test_cancelar_recusa_propostas_pendentes(): void
    {
        $ordem = $this->pedir('ordem-cancelar-propostas');
        $proposta = $this->lance($this->criarMotoristaAprovado(), $ordem, 3000);

        $this->ordens->cancelar($this->usuarioId, $ordem->id);

        $this->assertSame('recusada', $proposta->fresh()->status);
    }

    public function test_cancelar_depois_do_aceite_e_recusado_inv044_com_a_frase_aprovada(): void
    {
        $ordem = $this->freteContratado($this->usuarioId, $this->fazendaId, $this->criarMotoristaAprovado(), 5000, 'ordem-nao-cancela');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Este pedido já tem motorista contratado e não se cancela. Se o frete não vai acontecer, use "Desfazer a contratação".');
        $this->ordens->cancelar($this->usuarioId, $ordem->id);
    }

    public function test_concluir_exige_status_aceita(): void
    {
        $ordem = $this->pedir('ordem-nao-concluida');

        $this->expectException(DomainException::class);
        $this->ordens->concluir($this->usuarioId, $ordem->id);
    }

    public function test_concluir_a_partir_de_aceita_funciona(): void
    {
        $ordem = $this->freteContratado($this->usuarioId, $this->fazendaId, $this->criarMotoristaAprovado(), 5000, 'ordem-concluir');

        $resultado = $this->ordens->concluir($this->usuarioId, $ordem->id);

        $this->assertSame('concluida', $resultado['ordem_frete']->status);
        $this->assertNotNull($resultado['ordem_frete']->concluida_em);
    }

    // ── O motorista não tem vínculo de fazenda (FM7 = A) ────────────────

    public function test_motorista_sem_fazenda_e_contratado_por_qualquer_fazenda(): void
    {
        $motorista = $this->criarMotoristaAprovado();

        $ordem = $this->freteContratado($this->usuarioId, $this->fazendaId, $motorista, 5000, 'ordem-sem-vinculo');

        $this->assertSame('aceita', $ordem->status);
        $this->assertNull($motorista->fresh()->fazenda_id);
    }
}
