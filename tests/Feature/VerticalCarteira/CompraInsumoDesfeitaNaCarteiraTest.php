<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Lancamento;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalCompraInsumo\PreparaFazendaDeInsumo;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc4: a compra de insumo desfeita volta à
 * Carteira pelo caminho de sempre. O consumidor de forma_pagamento_liquidada
 * lança a entrada "Compra de Insumo #N desfeita: valor de volta", na data da
 * compra, e o saldo fecha sem a compra desfeita; reprocessar não duplica.
 */
class CompraInsumoDesfeitaNaCarteiraTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo('ana@fazenda.com');
    }

    private function saldoDaCarteira(): float
    {
        return (float) Lancamento::get()->sum(fn (Lancamento $l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
    }

    public function test_valor_volta_como_entrada_na_data_da_compra_e_o_saldo_fecha_sem_a_compra(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 10, 'valor_unitario' => 42],
        ], '2026-12-01', 'cart-1');
        $desfeita = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Sal proteinado', 'unidade' => 'saco'], 'quantidade' => 30, 'valor_unitario' => 6.5],
        ], '2026-12-02', 'cart-2');
        app(OutboxService::class)->processarPendentes();
        $this->assertEqualsWithDelta(-615.0, $this->saldoDaCarteira(), 0.001, 'as duas compras saíram da Carteira');

        $this->auth()->postJson("/api/compras-insumo/{$desfeita}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'cart-desfaz'])->assertStatus(201);
        app(OutboxService::class)->processarPendentes();
        app(OutboxService::class)->processarPendentes();

        $this->assertSame(3, Lancamento::count());
        $entrada = Lancamento::where('tipo', 'entrada')->sole();
        $this->assertEquals(195, $entrada->valor);
        $this->assertSame("Compra de Insumo #{$desfeita} desfeita: valor de volta", $entrada->descricao);
        $this->assertSame('2026-12-02', $entrada->data_lancamento->format('Y-m-d'));
        $this->assertSame('automatico', $entrada->origem);
        $this->assertEqualsWithDelta(-420.0, $this->saldoDaCarteira(), 0.001);
    }
}
