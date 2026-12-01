<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\CompraItem;
use App\Models\FormaPagamentoHistorico;
use App\Models\Lancamento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d, casos 8 a 14 da DA32: receber uma conta com um animal (a compra
 * entra pelo valor da troca, que vira o custo do animal) e a parcela em
 * arroba. Contas a receber criadas direto no banco: nenhuma rota cria uma
 * pendente hoje.
 */
class TrocaAReceberArrobaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    public function test_caso8_receber_animal_que_vale_mais_acertada_agora(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3180, 'Venda a prazo');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3420.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $p->refresh();
        $this->assertEqualsWithDelta(3180.00, (float) $p->valor, 0.001);
        $this->assertEqualsWithDelta(3180.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(3420.00, (float) $p->valor_troca, 0.001);

        $compra = $this->compraDaTroca($p);
        $this->assertSame('animal-recebido-em-pagamento', $compra->fornecedor->chave_sistema);
        $this->assertEqualsWithDelta(3420.00, (float) $compra->valor_total, 0.001);
        $animal = Animal::findOrFail($p->animal_id);
        $this->assertEqualsWithDelta(3420.00, (float) $animal->custo_aquisicao, 0.001, 'o animal entra com custo igual ao valor da troca');
        $this->assertEqualsWithDelta(3420.00, (float) CompraItem::where('compra_id', $compra->id)->sole()->valor, 0.001);

        $obrigacao = $this->obrigacaoDaCompra($compra);
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $this->assertEqualsWithDelta(3420.00, (float) $obrigacao->valor, 0.001);
        $this->assertSame('pago', $obrigacao->status);
        $parcelas = $this->parcelasPorNome($obrigacao);
        $this->assertEqualsWithDelta(3180.00, (float) $parcelas['Troca: Venda a prazo']->valor, 0.001);
        $dif = $parcelas['Diferença da troca: Venda a prazo'];
        $this->assertSame($p->id, $dif->diferenca_de_forma_pagamento_id);
        $this->assertEqualsWithDelta(240.00, (float) $dif->valor, 0.001);
        $this->assertSame($this->hoje(), $dif->pago_em->toDateString());

        $this->assertEqualsWithDelta(-240.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('saida', Lancamento::where('forma_pagamento_id', $dif->id)->sole()->tipo);
    }

    public function test_caso9_receber_animal_que_vale_mais_diferenca_a_pagar_em_aberto(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 2870, 'Venda de bezerros');

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'valor_animal' => 3015.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-22',
        ])->assertOk();

        $compra = $this->compraDaTroca($p);
        $this->assertEqualsWithDelta(3015.00, (float) $compra->valor_total, 0.001);
        $obrigacao = $this->obrigacaoDaCompra($compra);
        $this->assertSame('parcial', $obrigacao->status);
        $dif = $this->parcelasPorNome($obrigacao)['Diferença da troca: Venda de bezerros'];
        $this->assertEqualsWithDelta(145.00, (float) $dif->valor, 0.001);
        $this->assertNull($dif->pago_em);
        $this->assertSame('2026-12-22', $dif->vencimento->toDateString());
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);

        $this->liquidar($token, $dif->id, [])->assertOk();
        $this->assertEqualsWithDelta(-145.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso10_receber_animal_que_vale_menos_divide_e_o_resto_fica_a_receber(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 1310, 'Venda de novilhas', vencimento: '2026-04-01');

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'valor_animal' => 1125.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-18',
        ])->assertOk();

        $p->refresh();
        $this->assertEqualsWithDelta(1125.00, (float) $p->valor, 0.001);
        $this->assertEqualsWithDelta(1125.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(1125.00, (float) $p->valor_troca, 0.001);
        $historico = FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->sole();
        $this->assertEqualsWithDelta(1310.00, (float) $historico->valor, 0.001);
        $this->assertSame($usuario, $historico->alterado_por);

        $dif = $this->diferencaDe($p);
        $this->assertSame($p->obrigacao_financeira_id, $dif->obrigacao_financeira_id);
        $this->assertEqualsWithDelta(185.00, (float) $dif->valor, 0.001);
        $this->assertNull($dif->pago_em);
        $this->assertSame('2026-12-18', $dif->vencimento->toDateString());
        $this->assertSame('a_receber', $p->obrigacaoFinanceira->direcao);
        $this->assertSame('parcial', $p->obrigacaoFinanceira->status);
        $this->assertEqualsWithDelta(1310.00, (float) $p->obrigacaoFinanceira->formasPagamento()->sum('valor'), 0.001);

        $compra = $this->compraDaTroca($p);
        $this->assertEqualsWithDelta(1125.00, (float) $compra->valor_total, 0.001);
        $this->assertEqualsWithDelta(1125.00, (float) Animal::findOrFail($p->animal_id)->custo_aquisicao, 0.001);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);

        // Quando o resto entra em dinheiro, a Carteira ganha só ele.
        $this->liquidar($token, $dif->id, [])->assertOk();
        $this->assertEqualsWithDelta(185.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso11_receber_animal_que_vale_menos_resto_recebido_agora(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 4320, 'Venda do lote');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 4105.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $dif = $this->diferencaDe($p);
        $this->assertEqualsWithDelta(215.00, (float) $dif->valor, 0.001);
        $this->assertSame($this->hoje(), $dif->pago_em->toDateString());
        $this->assertSame('pago', $p->obrigacaoFinanceira->status);
        $this->assertEqualsWithDelta(4105.00, (float) $this->compraDaTroca($p)->valor_total, 0.001);
        $this->assertEqualsWithDelta(215.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('entrada', Lancamento::where('forma_pagamento_id', $dif->id)->sole()->tipo);
    }

    public function test_caso12_arroba_a_pagar_animal_vale_menos_a_parcela_passa_a_reais(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1500, 'status' => 'ativo']);
        $p = $this->parcela($fazenda, 'a_pagar', 6, 'Arrendamento em arroba', 'arroba', totalConta: 1875);

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'cotacao_arroba' => 312.50, 'valor_animal' => 1640.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-26',
        ])->assertOk();

        $p->refresh();
        $this->assertSame('dinheiro', $p->unidade);
        $this->assertEqualsWithDelta(1640.00, (float) $p->valor, 0.001);
        $this->assertEqualsWithDelta(1640.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(1640.00, (float) $p->valor_troca, 0.001);
        $this->assertEqualsWithDelta(312.50, (float) $p->cotacao_arroba_na_liquidacao, 0.001);
        $historico = FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->sole();
        $this->assertSame('arroba', $historico->unidade);
        $this->assertEqualsWithDelta(6.00, (float) $historico->valor, 0.001);

        $dif = $this->diferencaDe($p);
        $this->assertSame('dinheiro', $dif->unidade);
        $this->assertEqualsWithDelta(235.00, (float) $dif->valor, 0.001);
        $this->assertNull($dif->pago_em);
        $this->assertSame($p->obrigacao_financeira_id, $dif->obrigacao_financeira_id);

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(1640.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(1500.00, (float) $venda->cpv, 0.001);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso13_arroba_a_pagar_animal_vale_mais_a_parcela_continua_em_arroba(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1300, 'status' => 'ativo']);
        $p = $this->parcela($fazenda, 'a_pagar', 4, 'Arrendamento', 'arroba', totalConta: 1400);

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'cotacao_arroba' => 350, 'valor_animal' => 1530.00, 'acerto_diferenca' => 'dinheiro',
        ])->assertOk();

        $p->refresh();
        $this->assertSame('arroba', $p->unidade);
        $this->assertEqualsWithDelta(4.00, (float) $p->valor, 0.001);
        $this->assertEqualsWithDelta(1400.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(1530.00, (float) $p->valor_troca, 0.001);

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(1530.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(230.00, (float) $venda->receita_liquida, 0.001);
        $parcelas = $this->parcelasPorNome($this->obrigacaoDaVenda($venda));
        $this->assertEqualsWithDelta(1400.00, (float) $parcelas['Troca: Arrendamento']->valor, 0.001);
        $this->assertEqualsWithDelta(130.00, (float) $parcelas['Diferença da troca: Arrendamento']->valor, 0.001);
        $this->assertNotNull($parcelas['Diferença da troca: Arrendamento']->pago_em);
        $this->assertEqualsWithDelta(130.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso14_arroba_a_receber_animal_vale_o_mesmo_sem_diferenca(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 5, 'Venda em arroba', 'arroba', totalConta: 1492);

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'cotacao_arroba' => 298.40, 'valor_animal' => 1492.00])->assertOk();

        $p->refresh();
        $this->assertSame('arroba', $p->unidade);
        $this->assertEqualsWithDelta(1492.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(1492.00, (float) $p->valor_troca, 0.001);
        $compra = $this->compraDaTroca($p);
        $this->assertEqualsWithDelta(1492.00, (float) $compra->valor_total, 0.001);
        $this->assertEqualsWithDelta(1492.00, (float) Animal::findOrFail($p->animal_id)->custo_aquisicao, 0.001);
        $this->assertNull($this->diferencaDe($p));
        $this->assertCount(1, $this->obrigacaoDaCompra($compra)->formasPagamento);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }
}
