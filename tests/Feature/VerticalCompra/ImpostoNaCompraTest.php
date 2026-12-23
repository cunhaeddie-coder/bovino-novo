<?php

namespace Tests\Feature\VerticalCompra;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Compra;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Negociacao;
use App\Models\ObrigacaoFinanceira;
use App\Services\CompraService;
use App\Services\ConfiguracaoFiscalService;
use App\Services\Desfazer\DesfazerCompraService;
use App\Services\FormaPagamentoService;
use App\Services\PagosERecebidos;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\Feature\VerticalVenda\Concerns\VendeNoMarketplace;
use Tests\TestCase;

/**
 * E5-A4.08 (IM3, DQ11, PL6, DF1): o imposto na compra de animais, a parcela própria, o desfazer e o lado de quem compra no Marketplace.
 */
class ImpostoNaCompraTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;
    use VendeNoMarketplace;

    private int $fazenda;

    private int $dono;

    private string $token;

    private int $fornecedor;

    private int $chaves = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-12 15:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('ana@saojoao.com');
        $this->fornecedor = Fornecedor::create(['fazenda_dona_id' => $this->fazenda, 'nome' => 'Fazenda São João'])->id;
    }

    /** @param  list<float|int>  $valores */
    private function comprar(array $valores, ?float $imposto = null, ?string $vencimento = null, ?string $chave = null, string $dia = '2027-03-12'): Compra
    {
        return app(CompraService::class)->registrar(
            $this->dono, $this->fazenda, $this->fornecedor, $valores, $dia.' 10:00:00', $chave ?? 'compra-'.(++$this->chaves),
            impostoPago: $imposto, vencimentoImposto: $vencimento
        )['compra'];
    }

    private function custos(Compra $compra): array
    {
        return $compra->itens()->orderBy('id')->get()->map(fn ($i) => (string) Animal::find($i->animal_id)->custo_aquisicao)->all();
    }

    private function parcelaDoImposto(Compra $compra): ?FormaPagamento
    {
        $conta = ObrigacaoFinanceira::where('compra_id', $compra->id)->where('imposto', true)->first();

        return $conta?->formasPagamento()->first();
    }

    private function desfazer(Compra $compra): void
    {
        app(DesfazerCompraService::class)->desfazer($this->dono, $this->fazenda, $compra->id, 'desfazer-'.(++$this->chaves));
    }

    private function liquidar(FormaPagamento $forma, string $dia): void
    {
        app(FormaPagamentoService::class)->liquidar($this->dono, $forma->id, pagoEm: $dia);
    }

    public function test_o_exemplo_dos_20_bezerros_custa_2472_cada_e_a_parcela_nasce_pendente_no_dia_da_compra(): void
    {
        $compra = $this->comprar(array_fill(0, 20, 2400.00), 1440.00);

        $this->assertSame(array_fill(0, 20, '2472.00'), $this->custos($compra));
        $this->assertSame('1440.00', (string) $compra->imposto_pago);
        $this->assertSame('48000.00', (string) $compra->valor_total);
        $this->assertSame('48000.00', (string) $compra->obrigacaoFinanceira->valor);
        $this->assertSame('2400.00', (string) $compra->itens()->first()->valor);

        $parcela = $this->parcelaDoImposto($compra);
        $this->assertSame(['Imposto da compra', '1440.00', '2027-03-12', null], [
            $parcela->nome, (string) $parcela->valor, $parcela->vencimento->toDateString(), $parcela->pago_em,
        ]);
    }

    public function test_o_rateio_e_pelo_valor_e_o_centavo_que_sobra_vai_ao_ultimo(): void
    {
        // 100,00 em 1.000,00 + 2.000,00 + 4.000,00: 14,28 (14,2857), 28,57 (28,5714) e o resto, 57,15.
        $compra = $this->comprar([1000.00, 2000.00, 4000.00], 100.00, '2027-03-20');

        $this->assertSame(['1014.28', '2028.57', '4057.15'], $this->custos($compra));
        $this->assertSame('2027-03-20', $this->parcelaDoImposto($compra)->vencimento->toDateString());
    }

    public function test_sem_imposto_fica_como_hoje_e_o_reenvio_nao_cria_segunda_parcela(): void
    {
        $semImposto = $this->comprar([1900.00, 2100.00]);
        $this->assertSame(['1900.00', '2100.00'], $this->custos($semImposto));
        $this->assertNull($semImposto->imposto_pago);
        $this->assertNull($this->parcelaDoImposto($semImposto));

        $this->comprar([1900.00, 2100.00], 37.00, chave: 'repetida');
        $this->comprar([1900.00, 2100.00], 37.00, chave: 'repetida');
        $this->assertSame(1, ObrigacaoFinanceira::where('imposto', true)->count());
        $this->assertSame(1, FormaPagamento::where('nome', 'Imposto da compra')->count());
    }

    public function test_as_recusas(): void
    {
        foreach ([
            [0.0, null, 'Valor maior que zero, com até 2 casas.'],
            [-3.0, null, 'Valor maior que zero, com até 2 casas.'],
            [10.005, null, 'Valor maior que zero, com até 2 casas.'],
            [4000.01, null, 'O imposto não pode ser maior que o valor da compra.'],
            [40.0, '2027-03-11', 'O vencimento do imposto não pode ser antes da compra.'],
        ] as [$imposto, $vencimento, $frase]) {
            try {
                $this->comprar([1900.00, 2100.00], $imposto, $vencimento);
                $this->fail('Não recusou '.$imposto);
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }
        $this->assertSame(0, Compra::count());
    }

    public function test_o_desfazer_cancela_a_parcela_pendente(): void
    {
        $compra = $this->comprar([1900.00, 2100.00], 55.00);

        $this->desfazer($compra);

        $this->assertNotNull($this->parcelaDoImposto($compra)->cancelada_em);
        // Volta só o que foi pago: os 4.000,00 à vista.
        $this->assertSame('4000.00', (string) ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole()->valor);
    }

    public function test_o_desfazer_devolve_o_imposto_pago_no_dia_e_a_aba_desfeitos_soma_as_duas_contas(): void
    {
        $compra = $this->comprar([1900.00, 2100.00], 55.00);
        $this->liquidar($this->parcelaDoImposto($compra), '2027-03-12');

        $this->desfazer($compra);

        $this->assertSame('4055.00', (string) ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole()->valor);
        $desfeitos = app(PagosERecebidos::class)->ler($this->fazenda)['desfeitos'];
        $this->assertCount(1, $desfeitos);
        $this->assertSame('4055.00', $desfeitos[0]['valor']);
    }

    public function test_o_imposto_pago_noutro_dia_segura_o_desfazer(): void
    {
        $compra = $this->comprar([1900.00, 2100.00], 55.00, dia: '2027-03-10');
        $this->liquidar($this->parcelaDoImposto($compra), '2027-03-11');

        try {
            $this->desfazer($compra);
            $this->fail('Não segurou.');
        } catch (RecusaPorFato $e) {
            $this->assertStringContainsString('11/03/2027', $e->getMessage());
        }
        $this->assertSame(0, ObrigacaoFinanceira::whereNotNull('desfazer_id')->count());
    }

    public function test_a_rota_recebe_os_campos_e_a_lista_e_o_detalhe_devolvem_a_parcela(): void
    {
        $resposta = $this->withToken($this->token)->postJson('/api/compras', [
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'valores_por_animal' => [1900, 2100],
            'data_compra' => '2027-03-12', 'chave_idempotencia' => 'rota', 'imposto_pago' => 55.5, 'imposto_vencimento' => '2027-03-25',
        ]);
        $this->assertSame(201, $resposta->getStatusCode(), $resposta->getContent());
        $id = $resposta->json('compra.id');

        foreach ([
            $this->withToken($this->token)->getJson('/api/compras?fazenda_id='.$this->fazenda)->assertOk()->json('compras.0'),
            $this->withToken($this->token)->getJson("/api/compras/{$id}?fazenda_id={$this->fazenda}")->assertOk()->json('compra'),
        ] as $lida) {
            $this->assertSame('55.50', $lida['imposto_pago']);
            $this->assertSame(['Imposto da compra', '55.50', '2027-03-25', null], [
                $lida['imposto_parcela']['nome'], $lida['imposto_parcela']['valor'], $lida['imposto_parcela']['vencimento'], $lida['imposto_parcela']['pago_em'],
            ]);
        }
    }

    /** A venda da minha fazenda no Marketplace; devolve a compra da outra. */
    private function compraDoMarketplace(string $quemPaga, array $custos): Compra
    {
        app(ConfiguracaoFiscalService::class)->definirTaxa($this->dono, $this->fazenda, 0.015, '2027-01-01', $quemPaga, 'taxa-mkt');
        $animais = array_map(fn (float $custo) => Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id, $custos);
        $venda = $this->vendaDoMarketplace($this->fazenda, $this->dono, $animais, 58000.00, 'mkt-1');

        return Compra::findOrFail(Negociacao::where('venda_id', $venda->id)->value('compra_id'));
    }

    public function test_no_marketplace_com_o_comprador_desconta_quem_compra_herda_o_imposto_da_venda(): void
    {
        $compra = $this->compraDoMarketplace('comprador', [700.00, 900.00, 800.00]);

        $this->assertSame('57130.00', (string) $compra->obrigacaoFinanceira->valor);
        $this->assertSame('57130.00', (string) $compra->obrigacaoFinanceira->formasPagamento()->sole()->valor);
        $parcela = $this->parcelaDoImposto($compra);
        $this->assertSame(['Imposto descontado na compra', '870.00', '2027-03-12', null], [
            $parcela->nome, (string) $parcela->valor, $parcela->vencimento->toDateString(), $parcela->pago_em,
        ]);
        $this->assertNull($compra->imposto_pago);
        $this->assertSame(58000.00, round(array_sum(array_map('floatval', $this->custos($compra))), 2));
    }

    public function test_no_marketplace_com_eu_pago_a_compra_nasce_como_hoje(): void
    {
        $compra = $this->compraDoMarketplace('vendedor', [700.00]);

        $this->assertSame('58000.00', (string) $compra->obrigacaoFinanceira->valor);
        $this->assertNull($this->parcelaDoImposto($compra));
    }
}
