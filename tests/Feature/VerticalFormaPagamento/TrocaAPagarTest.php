<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\Lancamento;
use App\Models\Lote;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d, casos 1 a 7 da DA32 (DECISOES-ABERTAS #18): pagar uma conta com
 * um animal que vale mais, menos ou o mesmo que a parcela. A venda do animal
 * sai pelo valor da troca (lucro ou prejuízo certo sobre o custo), a parcela
 * fica paga ou dividida, a diferença nasce uma vez com nome e direção, e a
 * Carteira soma só o dinheiro que de fato entrou ou saiu.
 */
class TrocaAPagarTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    public function test_caso1_animal_vale_mais_acertada_agora_em_dinheiro(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $p->refresh();
        $this->assertSame($this->hoje(), $p->pago_em->toDateString());
        $this->assertSame('especie', $p->meio_liquidacao);
        $this->assertSame($animal->id, $p->animal_id);
        $this->assertEqualsWithDelta(1250.00, (float) $p->valor, 0.001);
        $this->assertEqualsWithDelta(1250.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(2480.00, (float) $p->valor_troca, 0.001);

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(2480.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $venda->cpv, 0.001);
        $this->assertEqualsWithDelta(480.00, (float) $venda->receita_liquida, 0.001, 'lucro de 480 sobre o custo');
        $this->assertEqualsWithDelta(2000.00, (float) $venda->animais()->first()->pivot->custo, 0.001);

        $obrigacao = $this->obrigacaoDaVenda($venda);
        $this->assertSame('a_receber', $obrigacao->direcao);
        $this->assertEqualsWithDelta(2480.00, (float) $obrigacao->valor, 0.001);
        $this->assertSame('pago', $obrigacao->status);
        $parcelas = $this->parcelasPorNome($obrigacao);
        $this->assertCount(2, $parcelas);

        $troca = $parcelas['Troca: Frete #7'];
        $this->assertEqualsWithDelta(1250.00, (float) $troca->valor, 0.001);
        $this->assertSame($this->hoje(), $troca->pago_em->toDateString());
        $this->assertNull($troca->meio_liquidacao);
        $this->assertNull($troca->diferenca_de_forma_pagamento_id);

        $dif = $parcelas['Diferença da troca: Frete #7'];
        $this->assertSame($p->id, $dif->diferenca_de_forma_pagamento_id);
        $this->assertSame('dinheiro', $dif->unidade);
        $this->assertEqualsWithDelta(1230.00, (float) $dif->valor, 0.001);
        $this->assertSame($this->hoje(), $dif->pago_em->toDateString());
        $this->assertSame($this->hoje(), $dif->vencimento->toDateString());
        $this->assertSame('dinheiro', $dif->meio_liquidacao);
        $this->assertEqualsWithDelta(1230.00, (float) $dif->valor_liquidado_reais, 0.001);

        $this->assertEqualsWithDelta(1230.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(3, Lancamento::count());
        $descricao = Lancamento::where('forma_pagamento_id', $dif->id)->sole();
        $this->assertSame('entrada', $descricao->tipo);
        $this->assertEqualsWithDelta(1230.00, (float) $descricao->valor, 0.001);
    }

    public function test_caso1_o_evento_da_parcela_leva_a_troca_inteira(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $venda = $this->vendaDaTroca($p);
        $dif = $this->diferencaDe($p);
        $evento = EventoDominio::where('chave_idempotencia', "forma-pagamento-{$p->id}:evento")->sole();
        $payload = $evento->payload;
        $this->assertSame('forma_pagamento_liquidada', $payload['tipo']);
        $this->assertSame($p->id, $payload['forma_pagamento_id']);
        $this->assertSame('especie', $payload['meio']);
        $this->assertSame($animal->id, $payload['animal_id']);
        $this->assertEqualsWithDelta(2480.00, (float) $payload['valor_troca'], 0.001);
        $this->assertEqualsWithDelta(1250.00, (float) $payload['valor_quitado'], 0.001);
        $this->assertSame($venda->id, $payload['venda_id']);
        $this->assertSame($dif->id, $payload['diferenca_forma_pagamento_id']);
        $this->assertEqualsWithDelta(1230.00, (float) $payload['diferenca_valor'], 0.001);
        $this->assertSame('a_receber', $payload['diferenca_direcao']);
        $this->assertSame('dinheiro', $payload['acerto_diferenca']);

        // A diferença acertada agora tem o próprio evento (vira lançamento).
        $this->assertSame(1, EventoDominio::where('chave_idempotencia', "forma-pagamento-{$dif->id}:evento")->count());
    }

    public function test_caso2_animal_vale_mais_diferenca_em_aberto_depois_liquidada(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1640);
        $p = $this->parcela($fazenda, 'a_pagar', 1370, 'Frete #8');

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1905.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20',
        ])->assertOk();

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(1905.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(265.00, (float) $venda->receita_liquida, 0.001);
        $obrigacao = $this->obrigacaoDaVenda($venda);
        $this->assertSame('parcial', $obrigacao->status);

        $dif = $this->parcelasPorNome($obrigacao)['Diferença da troca: Frete #8'];
        $this->assertEqualsWithDelta(535.00, (float) $dif->valor, 0.001);
        $this->assertNull($dif->pago_em);
        $this->assertSame('2026-12-20', $dif->vencimento->toDateString());
        $this->assertSame('a_receber', $obrigacao->direcao);

        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001, 'só saída e entrada de 1370 até a diferença entrar');
        $this->assertSame(0, Lancamento::where('forma_pagamento_id', $dif->id)->count());

        $this->liquidar($token, $dif->id, [])->assertOk();

        $this->assertEqualsWithDelta(535.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('pago', $obrigacao->fresh()->status);
    }

    public function test_caso3_animal_vale_menos_divide_a_parcela_e_acerta_o_resto_agora(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1900);
        $p = $this->parcela($fazenda, 'a_pagar', 2750, 'Parcela do trator', vencimento: '2026-03-15');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2315.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $p->refresh();
        $this->assertEqualsWithDelta(2315.00, (float) $p->valor, 0.001, 'a parcela passa a valer o animal');
        $this->assertEqualsWithDelta(2315.00, (float) $p->valor_liquidado_reais, 0.001);
        $this->assertEqualsWithDelta(2315.00, (float) $p->valor_troca, 0.001);
        $this->assertSame('especie', $p->meio_liquidacao);
        $this->assertNotNull($p->pago_em);

        $historico = FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->sole();
        $this->assertEqualsWithDelta(2750.00, (float) $historico->valor, 0.001);
        $this->assertSame('Parcela do trator', $historico->nome);
        $this->assertSame($usuario, $historico->alterado_por);

        $dif = $this->diferencaDe($p);
        $this->assertSame($p->obrigacao_financeira_id, $dif->obrigacao_financeira_id, 'o resto fica na mesma conta');
        $this->assertSame('Diferença da troca: Parcela do trator', $dif->nome);
        $this->assertEqualsWithDelta(435.00, (float) $dif->valor, 0.001);
        $this->assertSame($this->hoje(), $dif->pago_em->toDateString());
        $this->assertSame('dinheiro', $dif->meio_liquidacao);

        $obrigacao = $p->obrigacaoFinanceira;
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $this->assertSame('pago', $obrigacao->status);
        $this->assertEqualsWithDelta(2750.00, (float) $obrigacao->formasPagamento()->sum('valor'), 0.001, 'INV-031: a soma da conta continua o total');

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(2315.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(1900.00, (float) $venda->cpv, 0.001);
        $parcelasDaVenda = $this->obrigacaoDaVenda($venda)->formasPagamento;
        $this->assertCount(1, $parcelasDaVenda);
        $this->assertSame('Troca: Parcela do trator', $parcelasDaVenda->first()->nome);
        $this->assertEqualsWithDelta(2315.00, (float) $parcelasDaVenda->first()->valor, 0.001);

        $this->assertEqualsWithDelta(-435.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('saida', Lancamento::where('forma_pagamento_id', $dif->id)->sole()->tipo);
    }

    public function test_caso4_animal_vale_menos_resto_em_aberto_na_mesma_conta(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2640);
        $p = $this->parcela($fazenda, 'a_pagar', 3180, 'Parcela do pasto');

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2960.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-28',
        ])->assertOk();

        $dif = $this->diferencaDe($p);
        $this->assertSame($p->obrigacao_financeira_id, $dif->obrigacao_financeira_id);
        $this->assertEqualsWithDelta(220.00, (float) $dif->valor, 0.001);
        $this->assertNull($dif->pago_em);
        $this->assertSame('2026-12-28', $dif->vencimento->toDateString());
        $this->assertSame('parcial', $p->obrigacaoFinanceira->status);
        $this->assertEqualsWithDelta(2960.00, (float) $p->fresh()->valor, 0.001);

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(2960.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(320.00, (float) $venda->receita_liquida, 0.001);

        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);

        // O resto se liquida depois, em dinheiro, e só então sai do caixa.
        $this->liquidar($token, $dif->id, [])->assertOk();
        $this->assertEqualsWithDelta(-220.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('pago', $p->obrigacaoFinanceira->fresh()->status);
    }

    public function test_caso5_animal_de_lote_vende_pelo_valor_da_troca_com_custo_do_animal(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $lote = Lote::create(['fazenda_id' => $fazenda, 'nome' => 'Lote de teste']);
        $animais = collect([1850.00, 1100.00, 2150.00])->map(fn ($custo) => Animal::create(['fazenda_id' => $fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => $custo, 'status' => 'ativo']));
        $p = $this->parcela($fazenda, 'a_pagar', 1990, 'Ração');

        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animais[0]->id, 'valor_animal' => 2050.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-30',
        ])->assertOk();

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(2050.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(1850.00, (float) $venda->cpv, 0.001);
        $this->assertSame(2, $lote->animais()->where('status', 'ativo')->count());
        $this->assertEqualsWithDelta(3250.00, (float) $lote->animais()->where('status', 'ativo')->sum('custo_aquisicao'), 0.001);
        $dif = $this->diferencaDe($p);
        $this->assertEqualsWithDelta(60.00, (float) $dif->valor, 0.001);
        $this->assertSame('a_receber', $dif->obrigacaoFinanceira->direcao);
        $this->assertNull($dif->pago_em);
    }

    public function test_caso6_sem_valor_do_animal_vale_a_parcela_como_hoje(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 640);
        $p = $this->parcela($fazenda, 'a_pagar', 1510, 'Veterinário');

        $resposta = $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(1510.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(640.00, (float) $venda->cpv, 0.001);
        $parcelas = $this->obrigacaoDaVenda($venda)->formasPagamento;
        $this->assertCount(1, $parcelas);
        $this->assertSame('Troca: Veterinário', $parcelas->first()->nome);
        $this->assertEqualsWithDelta(1510.00, (float) $parcelas->first()->valor, 0.001);
        $this->assertNotNull($parcelas->first()->pago_em);
        $this->assertNull($this->diferencaDe($p));
        $this->assertEqualsWithDelta(1510.00, (float) $p->fresh()->valor_troca, 0.001);
        $resposta->assertJsonPath('troca.diferenca', null);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso6_valor_do_animal_igual_a_parcela_dito_explicitamente(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 640);
        $p = $this->parcela($fazenda, 'a_pagar', 1510, 'Veterinário');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1510.00])->assertOk();

        $this->assertEqualsWithDelta(1510.00, (float) $this->vendaDaTroca($p)->valor_bruto, 0.001);
        $this->assertNull($this->diferencaDe($p));
        $this->assertSame(0, FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->count(), 'parcela não é dividida');
        $this->assertEqualsWithDelta(1510.00, (float) $p->fresh()->valor_troca, 0.001);
    }

    public function test_caso7_o_caso_da_homologacao_pela_regra_nova_prejuizo_sobre_o_custo_sem_diferenca(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #9');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1250.00])->assertOk();

        $venda = $this->vendaDaTroca($p);
        $this->assertEqualsWithDelta(1250.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(2000.00, (float) $venda->cpv, 0.001);
        $this->assertEqualsWithDelta(-750.00, (float) $venda->receita_liquida, 0.001, 'o animal valeu menos que o custo: o prejuízo é real');
        $this->assertNull($this->diferencaDe($p));
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_a_recusa_da_diferenca_nao_deixa_nada_gravado(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00])->assertStatus(422);

        $this->assertNull($p->fresh()->pago_em);
        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertSame(0, Venda::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame(0, FormaPagamento::whereNotNull('diferenca_de_forma_pagamento_id')->count());
    }
}
