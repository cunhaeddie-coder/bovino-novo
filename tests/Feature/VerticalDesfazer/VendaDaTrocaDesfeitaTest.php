<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Venda;
use App\Services\IntelligenciaMercadoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.08, DF3): a venda da troca desfeita (linha `venda` em `desfazeres`) não conta como venda nos
 * leitores que somam para dinheiro: o preço médio da Inteligência de Mercado e os Pagos e recebidos. A viva continua.
 */
class VendaDaTrocaDesfeitaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function vendaViva(string $raca, string $estado, float $valor): void
    {
        $fazenda = Fazenda::create(['nome' => 'Vendedora '.uniqid(), 'estado' => $estado]);
        $animal = Animal::create(['fazenda_id' => $fazenda->id, 'custo_aquisicao' => 1, 'status' => 'vendido', 'raca' => $raca]);
        $venda = Venda::create([
            'fazenda_id' => $fazenda->id, 'chave_idempotencia' => uniqid('v'), 'animal_ids' => [$animal->id], 'data_venda' => '2026-12-06 10:00:00',
            'valor_bruto' => $valor, 'cpv' => 0, 'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => $valor,
        ]);
        $venda->animais()->attach($animal->id);
    }

    public function test_a_venda_da_troca_desfeita_sai_do_preco_medio_e_a_viva_fica(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        Fazenda::whereKey($fazenda)->update(['estado' => 'SP']);
        Feature::for(Fazenda::find($fazenda))->activate(IntelligenciaMercadoService::FEATURE);
        foreach ([3000.00, 3300.00, 3600.00] as $valor) {
            $this->vendaViva('Nelore', 'SP', $valor);
        }
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 2100.30, 'status' => 'ativo', 'raca' => 'Nelore']);
        $p = $this->parcela($fazenda, 'a_pagar', 1400.60, 'Frete #31');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 9000.10, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $antes = app(IntelligenciaMercadoService::class)->cotacoesRealizadas($usuario, $fazenda);
        $this->assertSame(4, $antes[0]['vendas_confirmadas'], 'a venda da troca viva conta');
        $this->assertEqualsWithDelta(4725.03, $antes[0]['preco_medio'], 0.01);

        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-troca-mercado'])->assertStatus(201);

        $depois = app(IntelligenciaMercadoService::class)->cotacoesRealizadas($usuario, $fazenda);
        $this->assertSame(3, $depois[0]['vendas_confirmadas'], 'só as vivas contam');
        $this->assertEqualsWithDelta(3300.00, $depois[0]['preco_medio'], 0.001);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'venda')->count());
    }

    public function test_a_venda_da_troca_desfeita_sai_dos_pagos_e_recebidos_e_a_viva_fica(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1800.20, 'status' => 'ativo']);
        $p = $this->parcela($fazenda, 'a_pagar', 1250.45, 'Frete #32');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1700.75, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $viva = $this->parcela($fazenda, 'a_receber', 777.30, 'Venda viva');
        $this->liquidar($token, $viva->id, ['meio' => 'dinheiro'])->assertOk();
        $valores = fn () => collect($this->como($token)->getJson("/api/pagos-e-recebidos?fazenda_id={$fazenda}")->assertOk()->json('itens'))->pluck('valor')->sort()->values()->all();
        $this->assertContains('450.30', $valores(), 'antes: a diferença da venda da troca aparece');

        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-troca-pagos'])->assertStatus(201);

        $this->assertSame(['777.30'], $valores(), 'só a venda viva aparece');
    }
}
