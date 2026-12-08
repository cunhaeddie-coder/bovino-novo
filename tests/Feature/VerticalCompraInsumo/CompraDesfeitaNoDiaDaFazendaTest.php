<?php

namespace Tests\Feature\VerticalCompraInsumo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DAr12 (DH1): a compra de insumo desfeita fica no dia da fazenda, não no dia de
 * UTC, na linha do insumo, na lista de compras e na recusa de desfazer de novo.
 */
class CompraDesfeitaNoDiaDaFazendaTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    /** @return array<string, array{string, string, string}> */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07', '07/12/2026'],
            'madrugada' => ['2026-12-08 03:30:00', '2026-12-08', '08/12/2026'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08', '08/12/2026'],
        ];
    }

    #[DataProvider('relogios')]
    public function test_a_compra_desfeita_cai_no_dia_da_fazenda(string $instante, string $dia, string $diaBr): void
    {
        $this->travelTo(Carbon::parse($instante, 'UTC'));
        $compra = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 7, 'valor_unitario' => 12.40],
            ['insumo_novo' => ['nome' => 'Sal mineral', 'unidade' => 'kg'], 'quantidade' => 3.5, 'valor_unitario' => 31.90],
        ], '2026-12-05 09:00:00', 'dia-compra');
        $vermifugo = $this->insumoDe('Vermífugo Ivermax')->id;
        $sal = $this->insumoDe('Sal mineral')->id;

        $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", [
            'fazenda_id' => $this->fazenda,
            'chave_idempotencia' => 'dia-desfaz',
        ])->assertStatus(201);

        foreach ([[$vermifugo, '-7.00'], [$sal, '-3.50']] as [$id, $quantidade]) {
            $linha = collect($this->auth()->getJson("/api/insumos/{$id}?fazenda_id={$this->fazenda}")->assertStatus(200)->json('movimentos'))
                ->firstWhere('tipo', 'compra_desfeita');
            $this->assertSame($dia, $linha['data']);
            $this->assertSame($quantidade, $linha['quantidade']);
        }

        $lista = $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}");
        $lista->assertStatus(200);
        $lista->assertJsonPath('compras.0.desfeita.em', $dia);

        $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", [
            'fazenda_id' => $this->fazenda,
            'chave_idempotencia' => 'dia-desfaz-outra',
        ])->assertStatus(422)->assertJsonPath('mensagem', "Esta compra já foi desfeita em {$diaBr}.");

        $forma = DB::table('formas_pagamento')->where('nome', 'à vista')->where('unidade', 'dinheiro')->orderByDesc('id')->first();
        $this->assertSame('2026-12-05', substr((string) $forma->pago_em, 0, 10), 'o estorno fica na data da compra');
    }
}
