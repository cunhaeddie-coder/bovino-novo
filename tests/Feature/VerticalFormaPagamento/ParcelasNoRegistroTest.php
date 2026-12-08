<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\EventoDominio;
use App\Models\Fornecedor;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Venda;
use App\Services\CompraService;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d / DA27: VendaService::registrar() e CompraService::registrar()
 * aceitam parcelas declaradas (soma igual ao total, paga com evento,
 * pendente sem evento); null continua sendo o "à vista" de hoje.
 */
class ParcelasNoRegistroTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->usuario] = $this->fazendaComDono('jose@x.com');
    }

    private function animal(float $custo = 2000): Animal
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    private function vender(Animal $animal, float $valor, ?array $parcelas, string $chave = 'venda-1')
    {
        return app(VendaService::class)->registrar($this->usuario, $this->fazenda, [$animal->id], $valor, HojeDaFazenda::de($this->fazenda)->agora(), $chave, $parcelas);
    }

    private function comprar(array $valores, ?array $parcelas, string $chave = 'compra-1')
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília']);

        return app(CompraService::class)->registrar($this->usuario, $this->fazenda, $fornecedor->id, $valores, HojeDaFazenda::de($this->fazenda)->agora(), $chave, $parcelas);
    }

    public function test_venda_sem_parcelas_continua_a_vista_paga_com_evento(): void
    {
        $r = $this->vender($this->animal(), 2480, null);

        $parcelas = $this->obrigacaoDaVenda($r['venda'])->formasPagamento;
        $this->assertCount(1, $parcelas);
        $this->assertSame('à vista', $parcelas->first()->nome);
        $this->assertNotNull($parcelas->first()->pago_em);
        $this->assertEqualsWithDelta(2480.00, (float) $parcelas->first()->valor_liquidado_reais, 0.001);
        $this->assertSame(1, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());
    }

    public function test_venda_com_parcelas_paga_e_pendente_cada_uma_no_seu_estado(): void
    {
        $r = $this->vender($this->animal(), 2480, [
            ['nome' => 'Troca: Frete #7', 'valor' => 1250, 'vencimento' => $this->hoje($this->fazenda), 'pago' => true],
            ['nome' => 'Diferença da troca: Frete #7', 'valor' => 1230, 'vencimento' => '2026-12-20', 'pago' => false],
        ]);

        $parcelas = $this->parcelasPorNome($this->obrigacaoDaVenda($r['venda']));
        $paga = $parcelas['Troca: Frete #7'];
        $this->assertSame($this->hoje($this->fazenda), $paga->pago_em->toDateString());
        $this->assertEqualsWithDelta(1250.00, (float) $paga->valor_liquidado_reais, 0.001);
        $this->assertNull($paga->meio_liquidacao);

        $pendente = $parcelas['Diferença da troca: Frete #7'];
        $this->assertNull($pendente->pago_em);
        $this->assertNull($pendente->valor_liquidado_reais);
        $this->assertSame('2026-12-20', $pendente->vencimento->toDateString());

        $this->assertSame('parcial', $this->obrigacaoDaVenda($r['venda'])->status);
        // Só a paga tem evento (e então Carteira): 1 entrada de 1250.
        $this->assertSame(1, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());
        $this->assertEqualsWithDelta(1250.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_venda_com_parcela_paga_em_dinheiro_e_ligada_a_diferenca_de_outra_parcela(): void
    {
        $origem = $this->parcela($this->fazenda, 'a_pagar', 1250, 'Frete #7');
        $r = $this->vender($this->animal(), 2480, [
            ['nome' => 'Troca: Frete #7', 'valor' => 1250, 'vencimento' => $this->hoje($this->fazenda), 'pago' => true],
            ['nome' => 'Diferença da troca: Frete #7', 'valor' => 1230, 'vencimento' => $this->hoje($this->fazenda), 'pago' => true, 'meio' => 'dinheiro', 'diferenca_de_forma_pagamento_id' => $origem->id],
        ]);

        $dif = $this->diferencaDe($origem);
        $this->assertSame('dinheiro', $dif->meio_liquidacao);
        $this->assertSame($this->obrigacaoDaVenda($r['venda'])->id, $dif->obrigacao_financeira_id);
        $this->assertSame('pago', $this->obrigacaoDaVenda($r['venda'])->status);
        $this->assertSame(2, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());
    }

    public function test_venda_com_soma_diferente_do_total_recusa_e_nao_grava_nada(): void
    {
        $animal = $this->animal();

        foreach ([[1250, 1229.99], [1250, 1230.01], [2480]] as $i => $valores) {
            $parcelas = collect($valores)->map(fn ($v, $k) => ['nome' => "p{$k}", 'valor' => $v, 'vencimento' => '2026-12-20', 'pago' => false])->all();
            $this->assertThrows(
                fn () => $this->vender($animal, $i === 2 ? 2479.99 : 2480, $parcelas, "venda-{$i}"),
                DomainException::class
            );
        }

        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertSame(0, Venda::count());
        $this->assertSame(0, ObrigacaoFinanceira::count());
        $this->assertSame(0, EventoDominio::count());
    }

    public function test_venda_recusa_parcela_de_valor_zero_ou_negativo_e_pendente_sem_vencimento(): void
    {
        $animal = $this->animal();
        $casos = [
            [['nome' => 'a', 'valor' => 2480, 'pago' => true], ['nome' => 'b', 'valor' => 0, 'pago' => true]],
            [['nome' => 'a', 'valor' => 2500, 'pago' => true], ['nome' => 'b', 'valor' => -20, 'pago' => true]],
            [['nome' => 'a', 'valor' => 2480, 'pago' => false]],
        ];
        foreach ($casos as $i => $parcelas) {
            $this->assertThrows(fn () => $this->vender($animal, 2480, $parcelas, "venda-{$i}"), DomainException::class);
        }

        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertSame(0, Venda::count());
    }

    public function test_compra_sem_parcelas_continua_a_vista(): void
    {
        $r = $this->comprar([3420], null);

        $parcelas = $this->obrigacaoDaCompra($r['compra'])->formasPagamento;
        $this->assertCount(1, $parcelas);
        $this->assertSame('à vista', $parcelas->first()->nome);
        $this->assertNotNull($parcelas->first()->pago_em);
    }

    public function test_compra_com_parcelas_soma_dos_animais_paga_com_evento_e_pendente_sem(): void
    {
        $r = $this->comprar([1800, 1620], [
            ['nome' => 'Troca: Venda a prazo', 'valor' => 3180, 'vencimento' => $this->hoje($this->fazenda), 'pago' => true],
            ['nome' => 'Diferença da troca: Venda a prazo', 'valor' => 240, 'vencimento' => '2026-12-22', 'pago' => false],
        ]);

        $obrigacao = $this->obrigacaoDaCompra($r['compra']);
        $this->assertEqualsWithDelta(3420.00, (float) $obrigacao->valor, 0.001);
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $parcelas = $this->parcelasPorNome($obrigacao);
        $this->assertNotNull($parcelas['Troca: Venda a prazo']->pago_em);
        $this->assertNull($parcelas['Diferença da troca: Venda a prazo']->pago_em);
        $this->assertSame('2026-12-22', $parcelas['Diferença da troca: Venda a prazo']->vencimento->toDateString());
        $this->assertSame('parcial', $obrigacao->status);
        $this->assertSame(1, EventoDominio::where('tipo', 'forma_pagamento_liquidada')->count());
        $this->assertEqualsWithDelta(-3180.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('saida', Lancamento::sole()->tipo);
    }

    public function test_compra_com_soma_diferente_do_total_recusa_e_nao_grava_nada(): void
    {
        $this->assertThrows(
            fn () => $this->comprar([3420], [
                ['nome' => 'a', 'valor' => 3180, 'pago' => true],
                ['nome' => 'b', 'valor' => 239.99, 'vencimento' => '2026-12-22', 'pago' => false],
            ]),
            DomainException::class
        );
        $this->assertThrows(fn () => $this->comprar([3420], [['nome' => 'a', 'valor' => 0, 'pago' => true], ['nome' => 'b', 'valor' => 3420, 'pago' => true]], 'compra-2'), DomainException::class);

        $this->assertSame(0, Compra::count());
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, ObrigacaoFinanceira::count());
        $this->assertSame(0, EventoDominio::count());
    }
}
