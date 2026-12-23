<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A4.02: quem paga o imposto da venda. */
class MigracaoQuemPagaTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_540002_quem_paga_o_imposto';

    /** @param  array<string, mixed>  $extra */
    private function venda(array $extra = []): Venda
    {
        return Venda::create($extra + [
            'fazenda_id' => $this->fazenda(), 'chave_idempotencia' => 'venda-1', 'animal_ids' => [], 'data_venda' => '2026-02-15 10:00:00',
            'valor_bruto' => 30000, 'cpv' => 12000, 'deducao_fiscal' => 450, 'fiscal_e_premissa' => false, 'receita_liquida' => 17550,
        ]);
    }

    public function test_sobe_desce_e_sobe_com_uma_venda_de_antes_igual(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('vendas', 'quem_paga_imposto'));
        $id = $this->venda()->id;
        $antes = (array) $this->linha($id, 'vendas');

        $this->migracao(self::MIGRACAO)->up();

        $depois = (array) $this->linha($id, 'vendas');
        $this->assertSame($antes, array_intersect_key($depois, $antes));
        $this->assertNull($depois['quem_paga_imposto']);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertSame($antes, (array) $this->linha($id, 'vendas'));
        $this->migracao(self::MIGRACAO)->up();
        $this->assertTrue(Schema::hasColumn('vendas', 'quem_paga_imposto'));
    }

    public function test_o_down_para_com_quem_paga_gravado(): void
    {
        $id = $this->venda(['quem_paga_imposto' => 'comprador'])->id;

        $this->recusaDescer(self::MIGRACAO, '1 venda(s)');
        $this->assertSame('comprador', DB::table('vendas')->where('id', $id)->value('quem_paga_imposto'));
    }
}
