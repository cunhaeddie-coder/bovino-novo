<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Lancamento;
use App\Models\Venda;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d, caso 20 da DA32 (DA30 e DA29): a venda que nasceu de pagamento
 * com animal não se corrige (a troca é definitiva); a venda direta enviada
 * com a mesma chave, mas de parcela paga em dinheiro, continua corrigível; e
 * a Carteira descreve a diferença pelo nome. As mesmas vendas também são
 * conferidas em GET /api/vendas/{id} e GET /api/vendas (canal da 1c), para
 * prender a regra da DA19 nos dois lugares.
 */
class CorrecaoVendaDaTrocaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    private function corrigir(string $token, int $venda, array $animais, float $valor, string $chave)
    {
        return $this->como($token)->postJson("/api/vendas/{$venda}/corrigir", [
            'novos_animal_ids' => $animais, 'novo_valor_bruto' => $valor, 'chave_idempotencia' => $chave,
        ]);
    }

    public function test_venda_de_troca_com_diferenca_em_aberto_nao_se_corrige(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1640);
        $p = $this->parcela($fazenda, 'a_pagar', 1370, 'Frete #8');
        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1905.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20',
        ])->assertOk();
        $venda = $this->vendaDaTroca($p);
        $vendas = Venda::count();

        $this->corrigir($token, $venda->id, [$animal->id], 1300.00, 'corrige-1')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', "A venda #{$venda->id} é o animal entregue em pagamento de 'Frete #8' e não se corrige: a troca é definitiva, como qualquer liquidação.");

        $this->assertSame($vendas, Venda::count());
        $this->assertSame('vendido', $animal->fresh()->status);
        $this->assertEqualsWithDelta(1905.00, (float) $venda->fresh()->valor_bruto, 0.001);
        $this->assertSame(2, $this->obrigacaoDaVenda($venda)->formasPagamento()->count(), 'a diferença e a troca seguem como estavam');
    }

    public function test_venda_de_troca_sem_diferenca_tambem_nao_se_corrige(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 640);
        $p = $this->parcela($fazenda, 'a_pagar', 1510, 'Veterinário');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();
        $venda = $this->vendaDaTroca($p);

        $this->corrigir($token, $venda->id, [$animal->id], 1400.00, 'corrige-2')->assertStatus(422);

        $this->assertSame(1, Venda::count());
        $this->assertSame('vendido', $animal->fresh()->status);
    }

    public function test_venda_direta_com_a_chave_de_parcela_paga_em_dinheiro_continua_corrigivel(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 900, 'Parcela em dinheiro');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $a1 = $this->animal($fazenda, 1000);
        $a2 = $this->animal($fazenda, 1500);

        $criada = $this->como($token)->postJson('/api/vendas', [
            'fazenda_id' => $fazenda, 'animal_ids' => [$a1->id, $a2->id], 'valor_bruto' => 5000,
            'data_venda' => HojeDaFazenda::de($fazenda)->agora(), 'chave_idempotencia' => "forma-pagamento-{$p->id}:especie",
        ])->assertCreated();
        $vendaId = $criada->json('venda.id');

        $this->corrigir($token, $vendaId, [$a1->id], 3200.00, 'corrige-3')->assertOk();

        $correcao = Venda::where('venda_original_id', $vendaId)->sole();
        $this->assertEqualsWithDelta(3200.00, (float) $correcao->valor_bruto, 0.001);
        $this->assertSame('ativo', $a2->fresh()->status);
    }

    public function test_a_carteira_descreve_a_diferenca_pelo_nome_e_o_resto_como_sempre(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $this->assertEqualsWithDelta(1230.00, $this->saldoDaCarteira(), 0.001);

        $dif = $this->diferencaDe($p);
        $this->assertSame('Diferença da troca: Frete #7', Lancamento::where('forma_pagamento_id', $dif->id)->sole()->descricao);
        $troca = $this->obrigacaoDaVenda($this->vendaDaTroca($p))->formasPagamento()->where('nome', 'Troca: Frete #7')->sole();
        $venda = $this->vendaDaTroca($p);
        $this->assertSame("Venda #{$venda->id} liquidada", Lancamento::where('forma_pagamento_id', $troca->id)->sole()->descricao);
        $this->assertSame("Compra #{$p->obrigacaoFinanceira->compra_id} liquidada", Lancamento::where('forma_pagamento_id', $p->id)->sole()->descricao);
    }

    public function test_o_caso_20_nas_rotas_de_detalhe_e_lista_e_na_correcao(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');

        // venda que nasceu de pagar com animal (vale mais que a parcela; diferença em dinheiro)
        $animal = $this->animal($fazenda, 1500);
        $p = $this->parcela($fazenda, 'a_pagar', 1437.20, 'Parcela do trator');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1912.45, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $troca = $this->vendaDaTroca($p);

        // venda direta com a chave forjada, de parcela paga em dinheiro
        $q = $this->parcela($fazenda, 'a_pagar', 900, 'Parcela da cerca');
        $this->liquidar($token, $q->id, ['meio' => 'dinheiro'])->assertOk();
        $a1 = $this->animal($fazenda, 1100);
        $direta = $this->como($token)->postJson('/api/vendas', [
            'fazenda_id' => $fazenda, 'animal_ids' => [$a1->id], 'valor_bruto' => 2208.90,
            'data_venda' => HojeDaFazenda::de($fazenda)->agora(), 'chave_idempotencia' => "forma-pagamento-{$q->id}:especie",
        ])->assertCreated()->json('venda.id');

        $r = $this->como($token)->getJson("/api/vendas/{$troca->id}?fazenda_id={$fazenda}")->assertOk();
        $r->assertJsonPath('venda.origem.canal', 'pagamento_em_animal');
        $r->assertJsonPath('venda.origem.conta', 'Parcela do trator');
        $r->assertJsonPath('venda.animais.0.situacao.tipo', 'vendido');
        $r->assertJsonPath('venda.animais.0.situacao.canal', 'pagamento_em_animal');

        $this->como($token)->getJson("/api/vendas/{$direta}?fazenda_id={$fazenda}")->assertOk()
            ->assertJsonPath('venda.origem.canal', 'direta');

        $lista = collect($this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas'))->keyBy('id');
        $this->assertSame('pagamento_em_animal', $lista[$troca->id]['canal']);
        $this->assertSame('direta', $lista[$direta]['canal']);

        // correção: recusada só para a venda da troca
        $this->corrigir($token, $troca->id, [$animal->id], 1800.00, 'c20-troca')->assertStatus(422);
        $this->corrigir($token, $direta, [$a1->id], 2100.00, 'c20-direta')->assertOk();

        // a correção da direta continua direta, e a troca segue pagamento_em_animal
        $lista = collect($this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas'))->keyBy('id');
        $correcao = Venda::where('venda_original_id', $direta)->sole();
        $this->assertSame('direta', $lista[$correcao->id]['canal']);
    }

    public function test_animal_que_vale_menos_divide_a_parcela_e_a_venda_continua_reconhecida_como_troca(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1200);
        $p = $this->parcela($fazenda, 'a_pagar', 1437.20, 'Parcela do trator');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 912.45, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20'])->assertOk();
        $troca = $this->vendaDaTroca($p);
        $this->assertNotNull($p->fresh()->animal_id, 'a parcela mantém o id e guarda o animal');

        $r = $this->como($token)->getJson("/api/vendas/{$troca->id}?fazenda_id={$fazenda}")->assertOk();
        $r->assertJsonPath('venda.origem.canal', 'pagamento_em_animal');
        $r->assertJsonPath('venda.animais.0.situacao.tipo', 'vendido');
        $this->corrigir($token, $troca->id, [$animal->id], 800.00, 'c20-menos')->assertStatus(422);
    }
}
