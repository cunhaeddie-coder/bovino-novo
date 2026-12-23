<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Compra;
use App\Models\CompraInsumo;
use App\Models\ObrigacaoFinanceira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A4.03: o imposto pago na compra de animais e de insumo, e a marca da conta do imposto. */
class MigracaoImpostoTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_540003_imposto_da_compra';

    private const COLUNAS = ['compras' => 'imposto_pago', 'compras_insumo' => 'imposto_pago', 'obrigacoes_financeiras' => 'imposto'];

    private int $fazendaId;

    private int $fornecedorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazendaId = $this->fazenda();
        $this->fornecedorId = DB::table('fornecedores')->insertGetId(['nome' => 'Sítio Ipê', 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  class-string<Compra|CompraInsumo>  $modelo
     * @param  array<string, mixed>  $extra
     */
    private function compra(string $modelo, array $extra = []): int
    {
        return $modelo::create($extra + [
            'fazenda_id' => $this->fazendaId, 'fornecedor_id' => $this->fornecedorId, 'chave_idempotencia' => 'compra-'.uniqid(),
            'data_compra' => '2026-12-01 10:00:00', 'valor_total' => 48000, 'deducao_fiscal' => 0, 'fiscal_e_premissa' => true,
        ])->id;
    }

    /** @param  array<string, mixed>  $extra */
    private function conta(int $compra, array $extra = []): int
    {
        return ObrigacaoFinanceira::create($extra + [
            'fazenda_id' => $this->fazendaId, 'compra_id' => $compra, 'direcao' => 'a_pagar', 'valor' => 48000,
        ])->id;
    }

    public function test_sobe_desce_e_sobe_com_compras_e_conta_de_antes_iguais(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        foreach (self::COLUNAS as $tabela => $coluna) {
            $this->assertFalse(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
        }
        $compra = $this->compra(Compra::class);
        $ids = ['compras' => $compra, 'compras_insumo' => $this->compra(CompraInsumo::class), 'obrigacoes_financeiras' => $this->conta($compra)];
        $antes = [];
        foreach ($ids as $tabela => $id) {
            $antes[$tabela] = (array) $this->linha($id, $tabela);
        }

        $this->migracao(self::MIGRACAO)->up();

        foreach ($ids as $tabela => $id) {
            $depois = (array) $this->linha($id, $tabela);
            $this->assertSame($antes[$tabela], array_intersect_key($depois, $antes[$tabela]), $tabela);
        }
        $this->assertNull(Compra::find($ids['compras'])->imposto_pago);
        $this->assertNull(CompraInsumo::find($ids['compras_insumo'])->imposto_pago);
        $this->assertFalse(ObrigacaoFinanceira::find($ids['obrigacoes_financeiras'])->imposto);

        $this->migracao(self::MIGRACAO)->down();
        foreach ($ids as $tabela => $id) {
            $this->assertSame($antes[$tabela], (array) $this->linha($id, $tabela), $tabela);
        }
        $this->migracao(self::MIGRACAO)->up();
        foreach (self::COLUNAS as $tabela => $coluna) {
            $this->assertTrue(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
        }
    }

    public function test_o_down_para_com_imposto_na_compra_de_animais(): void
    {
        $id = $this->compra(Compra::class, ['imposto_pago' => 1440]);

        $this->recusaDescer(self::MIGRACAO, '1 compra(s) e 0 compra(s) de insumo');
        $this->assertSame('1440.00', Compra::find($id)->imposto_pago);
    }

    public function test_o_down_para_com_imposto_na_compra_de_insumo(): void
    {
        $id = $this->compra(CompraInsumo::class, ['imposto_pago' => 87.5]);

        $this->recusaDescer(self::MIGRACAO, '0 compra(s) e 1 compra(s) de insumo');
        $this->assertSame('87.50', CompraInsumo::find($id)->imposto_pago);
    }

    public function test_o_down_para_com_conta_marcada_como_imposto(): void
    {
        $id = $this->conta($this->compra(Compra::class), ['imposto' => true]);

        $this->recusaDescer(self::MIGRACAO, '1 conta(s) de imposto');
        $this->assertTrue(ObrigacaoFinanceira::find($id)->imposto);
    }
}
