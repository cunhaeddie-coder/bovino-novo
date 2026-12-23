<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\CompraInsumo;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Services\FormaPagamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * E5-A4.08 (IM3, DQ11, DF1): o imposto na compra de insumo entra no custo do estoque e vira uma parcela própria.
 */
class ImpostoNaCompraInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 15:00:00');
        $this->prepararFazendaDeInsumo();
    }

    /** @param  array<int, array<string, mixed>>  $itens */
    private function comImposto(array $itens, float|int $imposto, string $chave, string $dia = '2027-03-15', ?string $vencimento = null): int
    {
        return (int) $this->auth()->postJson('/api/compras-insumo', [
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'itens' => $itens, 'data_compra' => $dia,
            'chave_idempotencia' => $chave, 'imposto_pago' => $imposto, 'imposto_vencimento' => $vencimento,
        ])->assertSuccessful()->json('compra.id');
    }

    private function sal(int $sacos = 30, float $preco = 140.00): array
    {
        return ['insumo_novo' => ['nome' => 'Sal mineral', 'unidade' => 'kg', 'embalagem' => 'saco', 'embalagem_plural' => 'sacos', 'quantidade_por_embalagem' => 1],
            'quantidade_embalagens' => $sacos, 'preco_embalagem' => $preco];
    }

    private function parcela(int $compra): ?FormaPagamento
    {
        return ObrigacaoFinanceira::where('compra_insumo_id', $compra)->where('imposto', true)->first()?->formasPagamento()->first();
    }

    private function desfazer(int $compra, string $chave)
    {
        return $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    public function test_o_imposto_entra_no_custo_de_cada_unidade_e_o_preco_fica(): void
    {
        $compra = $this->comImposto([$this->sal()], 150.00, 'c1', vencimento: '2027-03-20');

        $sal = $this->insumoDe('Sal mineral');
        $this->assertSame('145.00', (string) $sal->valor_referencia);
        $this->assertSame('140.00', (string) $sal->preco_embalagem_referencia);
        $this->assertSame('4200.00', (string) CompraInsumo::find($compra)->valor_total);
        $this->assertSame('150.00', (string) CompraInsumo::find($compra)->imposto_pago);
        $parcela = $this->parcela($compra);
        $this->assertSame(['Imposto da compra', '150.00', '2027-03-20', null], [
            $parcela->nome, (string) $parcela->valor, $parcela->vencimento->toDateString(), $parcela->pago_em,
        ]);

        $lida = $this->auth()->getJson('/api/compras-insumo?fazenda_id='.$this->fazenda)->assertOk()->json('compras.0');
        $this->assertSame(['150.00', '150.00', '150.00'], [$lida['imposto_pago'], $lida['imposto_parcela']['valor'], $lida['itens'][0]['imposto']]);
    }

    public function test_o_rateio_entre_itens_fecha_ao_centavo_e_o_reenvio_nao_cria_outra_parcela(): void
    {
        $itens = [
            ['insumo_novo' => ['nome' => 'Vacina', 'unidade' => 'dose'], 'quantidade' => 10, 'valor_unitario' => 100],
            ['insumo_novo' => ['nome' => 'Arame', 'unidade' => 'kg'], 'quantidade' => 20, 'valor_unitario' => 100],
            ['insumo_novo' => ['nome' => 'Sal', 'unidade' => 'kg'], 'quantidade' => 40, 'valor_unitario' => 100],
        ];
        $this->comImposto($itens, 100.00, 'r1');
        $this->comImposto($itens, 100.00, 'r1');

        $lida = $this->auth()->getJson('/api/compras-insumo?fazenda_id='.$this->fazenda)->json('compras.0.itens');
        $this->assertSame(['14.28', '28.57', '57.15'], array_column($lida, 'imposto'));
        $this->assertSame(['101.43', '101.43', '101.43'], array_map(
            fn (string $nome) => (string) $this->insumoDe($nome)->valor_referencia, ['Vacina', 'Arame', 'Sal']
        ));
        $this->assertSame(1, ObrigacaoFinanceira::where('imposto', true)->count());
    }

    public function test_as_recusas_sem_gravar(): void
    {
        foreach ([
            [0, null, 'Valor maior que zero, com até 2 casas.'],
            [4200.01, null, 'O imposto não pode ser maior que o valor da compra.'],
            [10, '2027-03-14', 'O vencimento do imposto não pode ser antes da compra.'],
        ] as $i => [$imposto, $vencimento, $frase]) {
            $this->auth()->postJson('/api/compras-insumo', [
                'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'itens' => [$this->sal()], 'data_compra' => '2027-03-15',
                'chave_idempotencia' => "x{$i}", 'imposto_pago' => $imposto, 'imposto_vencimento' => $vencimento,
            ])->assertStatus(422)->assertJsonPath('mensagem', $frase);
        }
        $this->assertSame(0, CompraInsumo::count());
    }

    public function test_o_desfazer_cancela_o_imposto_pendente_e_a_referencia_da_compra_anterior_leva_o_imposto(): void
    {
        $primeira = $this->comImposto([$this->sal()], 150.00, 'd1');
        $sal = $this->insumoDe('Sal mineral')->id;
        $segunda = $this->comImposto([['insumo_id' => $sal, 'quantidade_embalagens' => 10, 'preco_embalagem' => 160]], 20.00, 'd2', vencimento: '2027-03-30');
        $this->assertSame('162.00', (string) $this->insumoDe('Sal mineral')->valor_referencia);

        $this->desfazer($segunda, 'df2')->assertStatus(201);

        $this->assertNotNull($this->parcela($segunda)->cancelada_em);
        $this->assertNull($this->parcela($primeira)->cancelada_em);
        $this->assertSame('145.00', (string) $this->insumoDe('Sal mineral')->valor_referencia);
        $this->assertSame('1600.00', (string) ObrigacaoFinanceira::whereNotNull('compra_insumo_desfeita_id')->sole()->valor);
    }

    public function test_o_imposto_pago_no_dia_volta_junto(): void
    {
        $compra = $this->comImposto([$this->sal()], 150.00, 'p1');
        app(FormaPagamentoService::class)->liquidar($this->usuarioId, $this->parcela($compra)->id, pagoEm: '2027-03-15');

        $this->desfazer($compra, 'pf')->assertStatus(201);

        $this->assertSame('4350.00', (string) ObrigacaoFinanceira::whereNotNull('compra_insumo_desfeita_id')->sole()->valor);
        $desfeitos = $this->auth()->getJson('/api/pagos-e-recebidos?fazenda_id='.$this->fazenda)->assertOk()->json('desfeitos');
        $this->assertSame(['4350.00'], array_column($desfeitos, 'valor'));
    }

    public function test_o_imposto_pago_noutro_dia_segura_o_desfazer_sem_efeito(): void
    {
        $compra = $this->comImposto([$this->sal()], 150.00, 's1', dia: '2027-03-13');
        app(FormaPagamentoService::class)->liquidar($this->usuarioId, $this->parcela($compra)->id, pagoEm: '2027-03-14');

        $this->desfazer($compra, 'sf')->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para desfazer: a 1ª parcela da compra foi paga em 14/03/2027. Desfaça o pagamento antes.');

        $this->assertSame(30.0, (float) $this->insumoDe('Sal mineral')->quantidade);
        $this->assertSame(0, ObrigacaoFinanceira::whereNotNull('compra_insumo_desfeita_id')->count());
    }

    public function test_sem_imposto_fica_como_hoje(): void
    {
        $compra = $this->comprarOk([$this->sal()], '2027-03-15', 'sem');

        $this->assertSame('140.00', (string) $this->insumoDe('Sal mineral')->valor_referencia);
        $this->assertNull(CompraInsumo::find($compra)->imposto_pago);
        $this->assertNull($this->parcela($compra));
    }
}
