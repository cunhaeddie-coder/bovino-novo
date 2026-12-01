<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Lancamento;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d, caso 20 da DA32 (DA30 e DA29): a venda que nasceu de pagamento
 * com animal não se corrige (a troca é definitiva); a venda direta enviada
 * com a mesma chave, mas de parcela paga em dinheiro, continua corrigível; e
 * a Carteira descreve a diferença pelo nome.
 *
 * Fora daqui, por depender da 1c ainda não mesclada: as mesmas vendas em
 * GET /api/vendas/{id} devem dar pagamento_em_animal e direta (prende a regra
 * da DA19 nos dois lugares).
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
            'data_venda' => now()->format('Y-m-d H:i:s'), 'chave_idempotencia' => "forma-pagamento-{$p->id}:especie",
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
}
