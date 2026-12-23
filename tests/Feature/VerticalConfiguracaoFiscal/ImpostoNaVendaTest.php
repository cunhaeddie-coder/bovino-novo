<?php

namespace Tests\Feature\VerticalConfiguracaoFiscal;

use App\Models\Animal;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use App\Services\ConfiguracaoFiscalService;
use App\Services\GtaService;
use App\Services\OutboxService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\Feature\VerticalVenda\Concerns\VendeNoMarketplace;
use Tests\TestCase;

/**
 * E5-A4.07 (IM1, IM2, DP4, INV-020, INV-031, PL6): o imposto da venda, pela taxa do dia da venda, com quem paga e a conta a receber.
 */
class ImpostoNaVendaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;
    use VendeNoMarketplace;

    private int $fazenda;

    private int $dono;

    private string $token;

    private int $chaves = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 15:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('ana@saojoao.com');
    }

    private function taxa(float $taxa, string $desde, string $quemPaga = 'vendedor'): void
    {
        app(ConfiguracaoFiscalService::class)->definirTaxa($this->dono, $this->fazenda, $taxa, $desde, $quemPaga, 'taxa-'.(++$this->chaves));
    }

    private function animal(float $custo): int
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id;
    }

    private function vender(float $valor, ?string $quemPaga = null, string $dia = '2027-02-15', float $custo = 1200.00, ?array $parcelas = null): Venda
    {
        return app(VendaService::class)->registrar(
            $this->dono, $this->fazenda, [$this->animal($custo)], $valor, $dia.' 10:00:00', 'venda-'.(++$this->chaves), $parcelas, quemPagaImposto: $quemPaga
        )['venda'];
    }

    private function corrigir(Venda $venda, float $valor, ?string $quemPaga = null): Venda
    {
        return app(VendaService::class)->corrigir($this->dono, $venda->id, $venda->animal_ids, $valor, 'correcao-'.(++$this->chaves), $quemPaga)['venda'];
    }

    private function saldo(): float
    {
        app(OutboxService::class)->processarPendentes();

        return round(Lancamento::get()->sum(fn (Lancamento $l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor), 2);
    }

    private function dinheiro(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    private function aReceber(Venda $venda): string
    {
        return $this->dinheiro(ObrigacaoFinanceira::where('venda_id', $venda->id)->sole()->valor);
    }

    /** DP4: a correção usa a taxa do dia da venda, e não a de hoje. */
    public function test_dp4_a_correcao_usa_a_taxa_do_dia_da_venda(): void
    {
        $this->taxa(0.015, '2027-01-01');
        $venda = $this->vender(30000.00);
        $this->assertSame('450.00', $this->dinheiro($venda->deducao_fiscal));

        $this->taxa(0.023, '2027-03-01');
        $correcao = $this->corrigir($venda, 32000.00);

        $this->assertSame('480.00', $this->dinheiro($correcao->deducao_fiscal));
        $this->assertEqualsWithDelta(0.015, (float) LancamentoFiscal::where('venda_id', $correcao->id)->sole()->taxa_aplicada, 0.00001);
        $this->assertSame('450.00', $this->dinheiro($venda->fresh()->deducao_fiscal), 'INV-062');
    }

    /** IM1: a taxa lançada depois, valendo desde antes da venda, entra na correção. */
    public function test_im1_a_correcao_usa_a_taxa_que_vale_no_dia_da_venda_mesmo_lancada_depois(): void
    {
        $this->taxa(0.015, '2027-01-01');
        $venda = $this->vender(30000.00);
        $this->taxa(0.023, '2027-02-01');

        $correcao = $this->corrigir($venda, 32000.00);

        $this->assertSame('736.00', $this->dinheiro($correcao->deducao_fiscal));
        $this->assertSame('30064.00', $this->dinheiro($correcao->receita_liquida), '32.000 - 1.200 de custo - 736');
    }

    public function test_im2_o_comprador_desconta_e_eu_pago_dao_a_mesma_receita_e_contas_diferentes(): void
    {
        $this->taxa(0.015, '2027-01-01', 'comprador');

        $desconta = $this->vender(40000.00);
        $eu = $this->vender(40000.00, 'vendedor');
        $pequena = $this->vender(9800.00, 'vendedor', custo: 700.00);

        $this->assertSame('comprador', $desconta->quem_paga_imposto);
        $this->assertSame('39400.00', $this->aReceber($desconta));
        $this->assertSame('39400.00', $this->dinheiro(FormaPagamento::whereHas('obrigacaoFinanceira', fn ($q) => $q->where('venda_id', $desconta->id))->sole()->valor));
        $this->assertSame('40000.00', $this->aReceber($eu));
        $this->assertSame('38200.00', $this->dinheiro($desconta->receita_liquida));
        $this->assertSame('38200.00', $this->dinheiro($eu->receita_liquida));
        $this->assertSame('9800.00', $this->aReceber($pequena));
        $this->assertSame('147.00', $this->dinheiro($pequena->deducao_fiscal));
        $this->assertSame('8953.00', $this->dinheiro($pequena->receita_liquida), '9.800 - 700 - 147');
        $this->assertEqualsWithDelta(39400.00 + 40000.00 + 9800.00, $this->saldo(), 0.001);
    }

    public function test_inv031_as_parcelas_somam_o_valor_a_receber(): void
    {
        $this->taxa(0.015, '2027-01-01', 'comprador');
        $parcelas = fn (float $entrada, float $resto) => [
            ['nome' => 'Entrada', 'valor' => $entrada, 'vencimento' => '2027-02-15', 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª', 'valor' => $resto, 'vencimento' => '2027-04-15', 'pago' => false],
        ];

        try {
            $this->vender(40000.00, parcelas: $parcelas(15000.00, 25000.00));
            $this->fail('as parcelas pelo valor bruto deviam ser recusadas');
        } catch (DomainException $e) {
            $this->assertSame('As parcelas somam R$ 40.000,00, e o valor a receber é R$ 39.400,00.', $e->getMessage());
        }
        $this->assertSame(0, Venda::count());
        $this->assertSame(1, Animal::where('status', 'ativo')->count(), 'o animal da venda recusada continua no rebanho');

        $venda = $this->vender(40000.00, parcelas: $parcelas(15000.00, 24400.00));
        $this->assertSame('39400.00', $this->aReceber($venda));
    }

    /** A Carteira recebe o que entrou: a correção lança a diferença dos valores a receber, e anular volta a zero. */
    public function test_im2_a_correcao_e_a_anulacao_com_o_comprador_desconta_fecham_a_carteira(): void
    {
        $this->taxa(0.015, '2027-01-01', 'comprador');
        $venda = $this->vender(40000.00);
        $this->assertEqualsWithDelta(39400.00, $this->saldo(), 0.001);

        $correcao = $this->corrigir($venda, 42000.00);
        $this->assertSame('comprador', $correcao->quem_paga_imposto);
        $this->assertSame('41370.00', $this->aReceber($correcao));
        $this->assertEqualsWithDelta(41370.00, $this->saldo(), 0.001);

        $outra = $this->corrigir($correcao, 42000.00, 'vendedor');
        $this->assertSame('42000.00', $this->aReceber($outra));
        $this->assertEqualsWithDelta(42000.00, $this->saldo(), 0.001);

        app(VendaService::class)->anular($this->dono, $outra->id, 'anular-1');
        $this->assertEqualsWithDelta(0.0, $this->saldo(), 0.001);
    }

    public function test_a_venda_de_antes_sem_quem_paga_conta_como_vendedor_na_correcao(): void
    {
        $this->taxa(0.015, '2027-01-01', 'comprador');
        $venda = $this->vender(30000.00, 'vendedor');
        Venda::whereKey($venda->id)->toBase()->update(['quem_paga_imposto' => null]);

        $correcao = $this->corrigir($venda->fresh(), 31000.00);

        $this->assertSame('vendedor', $correcao->quem_paga_imposto);
        $this->assertSame('31000.00', $this->aReceber($correcao));
    }

    public function test_sem_taxa_no_dia_a_venda_sai_sem_imposto_e_como_premissa(): void
    {
        $this->taxa(0.015, '2027-03-01', 'comprador');

        $venda = $this->vender(30000.00);

        $this->assertSame('0.00', $this->dinheiro($venda->deducao_fiscal));
        $this->assertTrue($venda->fiscal_e_premissa);
        $this->assertNull(LancamentoFiscal::where('venda_id', $venda->id)->sole()->taxa_aplicada);
        $this->assertSame('vendedor', $venda->quem_paga_imposto);
        $this->assertSame('30000.00', $this->aReceber($venda));
    }

    public function test_quem_paga_que_nao_existe_e_recusado_sem_efeito(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Quem paga o imposto?');

        $this->vender(30000.00, 'ninguem');
    }

    public function test_a_gta_a_separacao_e_o_marketplace_usam_o_padrao(): void
    {
        $this->taxa(0.015, '2027-01-01', 'comprador');

        $gtas = app(GtaService::class);
        $gta = $gtas->registrar($this->dono, $this->fazenda, [$this->animal(1100.00)], 'Frigorífico Pantanal', 1, 20000.00, '2027-03-09', 'gta-1')['gta'];
        $daGta = Venda::findOrFail($gtas->concluir($this->dono, $gta->id)['gta']->venda_id);

        $separacoes = app(SeparacaoVendaService::class);
        $separacao = $separacoes->registrar($this->dono, $this->fazenda, [$this->animal(1300.00)], 22000.00, '2027-03-09', 'separacao-1')['separacao'];
        $daSeparacao = Venda::findOrFail($separacoes->concluir($this->dono, $separacao->id)['separacao']->venda_id);

        $doMarketplace = $this->vendaDoMarketplace($this->fazenda, $this->dono, [$this->animal(1500.00)], 58000.00, 'mkt-1');

        foreach ([[$daGta, '19700.00'], [$daSeparacao, '21670.00'], [$doMarketplace, '57130.00']] as [$venda, $valor]) {
            $this->assertSame('comprador', $venda->quem_paga_imposto);
            $this->assertSame($valor, $this->aReceber($venda));
        }
    }

    /** PL6 = A: no pagamento com animal vale sempre "Eu pago". */
    public function test_pl6_o_pagamento_com_animal_grava_eu_pago(): void
    {
        Carbon::setTestNow('2027-03-10 15:00:00');
        $this->taxa(0.015, '2027-01-01', 'comprador');
        $parcela = $this->parcela($this->fazenda, 'a_pagar', 2500.00, 'Frete');
        $animal = $this->animal(900.00);

        $this->liquidar($this->token, $parcela->id, ['meio' => 'especie', 'animal_id' => $animal])->assertSuccessful();

        $venda = $this->vendaDaTroca($parcela->fresh());
        $this->assertSame('vendedor', $venda->quem_paga_imposto);
        $this->assertSame('2500.00', $this->aReceber($venda));
        $this->assertSame('37.50', $this->dinheiro($venda->deducao_fiscal));
    }
}
