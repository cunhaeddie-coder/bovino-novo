<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Services\CompraInsumoService;
use App\Services\Desfazer\DesfazerCompraService;
use App\Services\DesfazerCompraInsumoService;
use App\Services\FormaPagamentoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * E4-A2c.01 (DE22, item 1, FG2 = B): a `origem` da conta, nas duas leituras (`GET /api/formas-pagamento` e
 * `GET /api/pagos-e-recebidos`), traz `animal_ids`: os números dos animais, em ordem. Na compra, os dos itens; na compra
 * desfeita, os do desfazer; na venda, os da versão atual. Nulo nos outros tipos (frete, insumo, folha...).
 * Valores diferentes entre si (R3).
 */
class AnimaisNaOrigemTest extends TestCase
{
    use PreparaCompraDesfazivel;
    use PreparaTroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function animal(float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    /** @return array<int, array<string, mixed>> as parcelas (pendentes e pagas), com a origem */
    private function formas(string $filtro = ''): array
    {
        return $this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}{$filtro}")->assertOk()->json('formas_pagamento');
    }

    /** @return array<int, array<string, mixed>> */
    private function pagos(): array
    {
        return $this->auth()->getJson("/api/pagos-e-recebidos?fazenda_id={$this->fazenda}")->assertOk()->json('itens');
    }

    public function test_a_compra_de_animais_traz_os_animais_nas_pendentes_e_em_pagos_e_recebidos(): void
    {
        $c = $this->comprarGarrotesParcelados('2026-12-03', 'animais-compra');
        $this->assertCount(5, $c['animais']);

        $pendentes = $this->formas('&status=pendente');
        $this->assertCount(2, $pendentes);
        foreach ($pendentes as $forma) {
            $this->assertSame('compra', $forma['origem']['tipo']);
            $this->assertSame($c['animais'], $forma['origem']['animal_ids'], 'os 5 garrotes, em ordem de número');
            $this->assertSame(5, $forma['origem']['animais'], 'a contagem de antes continua');
        }

        $pagos = $this->pagos();
        $this->assertCount(1, $pagos);
        $this->assertSame('6000.00', $pagos[0]['valor']);
        $this->assertSame($c['animais'], $pagos[0]['origem']['animal_ids']);
    }

    public function test_a_venda_traz_os_animais_em_ordem_nas_pendentes_e_em_pagos_e_recebidos(): void
    {
        $a = $this->animal(612.40)->id;
        $b = $this->animal(845.15)->id;
        $c = $this->animal(1033.70)->id;
        // Os ids entram fora de ordem: a API devolve em ordem de número.
        app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$c, $a, $b], 6480.00, '2026-12-03 10:00:00', 'animais-venda', [
            ['nome' => 'Entrada', 'valor' => 2718.30, 'vencimento' => '2026-12-03', 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª parcela', 'valor' => 3761.70, 'vencimento' => '2027-01-10', 'pago' => false],
        ]);

        $pendentes = $this->formas('&status=pendente');
        $this->assertCount(1, $pendentes);
        $this->assertSame('venda', $pendentes[0]['origem']['tipo']);
        $this->assertSame([$a, $b, $c], $pendentes[0]['origem']['animal_ids']);
        $this->assertSame(3, $pendentes[0]['origem']['animais']);

        $pagos = $this->pagos();
        $this->assertCount(1, $pagos);
        $this->assertSame('2718.30', $pagos[0]['valor']);
        $this->assertSame([$a, $b, $c], $pagos[0]['origem']['animal_ids']);
    }

    public function test_a_venda_corrigida_traz_os_animais_da_versao_atual(): void
    {
        $a = $this->animal(701.25)->id;
        $b = $this->animal(955.80)->id;
        $c = $this->animal(1190.35)->id;
        $original = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$a, $b, $c], 6900.00, '2026-12-03 10:00:00', 'animais-venda-original')['venda'];
        app(VendaService::class)->corrigir($this->usuarioId, $original->id, [$a, $b], 4310.55, 'animais-venda-corrigida');

        $pagos = $this->pagos();
        $this->assertCount(1, $pagos, 'a versão atual, uma vez');
        $this->assertSame('4310.55', $pagos[0]['valor']);
        $this->assertTrue($pagos[0]['origem']['corrigida']);
        $this->assertSame([$a, $b], $pagos[0]['origem']['animal_ids'], 'os da versão atual, não os da original');
        $this->assertSame(2, $pagos[0]['origem']['animais']);
    }

    public function test_a_linha_da_volta_da_compra_desfeita_traz_os_animais_do_desfazer(): void
    {
        $c = $this->comprarGarrotesParcelados('2026-12-03', 'animais-compra-desfeita');
        $this->desfazerCompra($c['compra'], 'animais-desfaz')->assertStatus(201);

        $pagos = collect($this->pagos());
        $this->assertCount(2, $pagos);
        $saiu = $pagos->firstWhere('direcao', 'pago');
        $this->assertSame('compra', $saiu['origem']['tipo']);
        $this->assertSame($c['animais'], $saiu['origem']['animal_ids']);
        $voltou = $pagos->firstWhere('direcao', 'recebido');
        $this->assertSame('compra_desfeita', $voltou['origem']['tipo']);
        $this->assertSame($c['animais'], $voltou['origem']['animal_ids'], 'os de `detalhe.animal_ids` do desfazer');
        $this->assertSame(5, $voltou['origem']['animais']);
    }

    public function test_o_frete_e_a_compra_de_insumo_trazem_nulo(): void
    {
        // O frete: uma parcela paga e outra pendente.
        $ordem = OrdemFrete::create(['fazenda_id' => $this->fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => 'animais-frete']);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'ordem_frete_id' => $ordem->id, 'direcao' => 'a_pagar', 'valor' => 1237.80]);
        $paga = FormaPagamento::create(['obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Frete #7', 'unidade' => 'dinheiro', 'valor' => 618.45, 'data' => '2026-12-02', 'vencimento' => '2026-12-02']);
        FormaPagamento::create(['obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Frete #7 (2)', 'unidade' => 'dinheiro', 'valor' => 619.35, 'data' => '2026-12-02', 'vencimento' => '2026-12-30']);
        app(FormaPagamentoService::class)->liquidar($this->usuarioId, $paga->id);

        // O insumo, desfeito: a compra paga e a volta do dinheiro.
        $compra = app(CompraInsumoService::class)->registrar($this->usuarioId, $this->fazenda, $this->fornecedor, [
            ['insumo_novo' => ['nome' => 'Vermífugo', 'unidade' => 'frasco'], 'quantidade' => 6, 'valor_unitario' => 52.40],
        ], '2026-12-01', 'animais-insumo')['compra'];
        app(DesfazerCompraInsumoService::class)->desfazer($this->usuarioId, $this->fazenda, $compra->id, 'animais-insumo-desfaz');

        $pendentes = $this->formas('&status=pendente');
        $this->assertCount(1, $pendentes);
        $this->assertSame('frete', $pendentes[0]['origem']['tipo']);
        $this->assertArrayHasKey('animal_ids', $pendentes[0]['origem']);
        $this->assertNull($pendentes[0]['origem']['animal_ids']);

        $porTipo = collect($this->pagos())->keyBy(fn ($i) => $i['origem']['tipo'].':'.$i['direcao']);
        foreach (['frete:pago', 'compra_insumo:pago', 'compra_insumo_desfeita:recebido'] as $chave) {
            $this->assertTrue($porTipo->has($chave), $chave);
            $this->assertArrayHasKey('animal_ids', $porTipo[$chave]['origem']);
            $this->assertNull($porTipo[$chave]['origem']['animal_ids'], $chave);
        }
        $this->assertSame('314.40', $porTipo['compra_insumo:pago']['valor']);
    }

    public function test_a_compra_desfeita_pelo_servico_traz_os_mesmos_animais_do_desfazer(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'animais-servico');
        app(DesfazerCompraService::class)->desfazer($this->usuarioId, $this->fazenda, $c['compra'], 'animais-servico-desfaz');

        $voltou = collect($this->pagos())->firstWhere('direcao', 'recebido');
        $this->assertSame('14250.00', $voltou['valor']);
        $this->assertSame($c['animais'], $voltou['origem']['animal_ids']);
    }
}
