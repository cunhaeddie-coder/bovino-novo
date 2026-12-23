<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\ConfiguracaoFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.01: o tamanho e o valor da propriedade. Nascem em branco (INV-070), e a migração sobe, desce e sobe. */
class MigracaoTamanhoEValorTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520001_tamanho_e_valor_da_fazenda';

    private const COLUNAS = ['area_total_ha', 'area_pasto_ha', 'area_outras_ha', 'valor_propriedade', 'valor_propriedade_mes'];

    public function test_desce_e_sobe_com_linha_gravada_sem_perder_nada_e_em_branco(): void
    {
        $id = $this->configuracao($this->fazenda(), ['unidade_area' => 'alqueire_paulista', 'valor_desmama_macho' => 2130.50, 'conta_jovem' => 0.75]);

        $this->migracao(self::MIGRACAO)->down();
        foreach (self::COLUNAS as $coluna) {
            $this->assertFalse(Schema::hasColumn('configuracoes_fazenda', $coluna), $coluna);
        }
        $this->migracao(self::MIGRACAO)->up();

        $linha = $this->linha($id);
        $this->assertSame('alqueire_paulista', $linha->unidade_area);
        $this->assertEquals(2130.50, $linha->valor_desmama_macho);
        $this->assertEquals(0.75, $linha->conta_jovem);
        foreach (self::COLUNAS as $coluna) {
            $this->assertNull($linha->{$coluna}, "{$coluna} nasce em branco (INV-070)");
        }
    }

    public function test_o_modelo_grava_e_le_com_as_casas_certas(): void
    {
        ConfiguracaoFazenda::create([
            'fazenda_id' => $this->fazenda(), 'area_total_ha' => '2904.000000', 'area_pasto_ha' => '2057.123456', 'area_outras_ha' => '846.5',
            'valor_propriedade' => 18000000.25, 'valor_propriedade_mes' => '2026-03',
        ]);

        $lida = ConfiguracaoFazenda::sole();
        $this->assertSame('2904.000000', $lida->area_total_ha);
        $this->assertSame('2057.123456', $lida->area_pasto_ha);
        $this->assertSame('846.500000', $lida->area_outras_ha);
        $this->assertSame('18000000.25', $lida->valor_propriedade);
        $this->assertSame('2026-03', $lida->valor_propriedade_mes);
    }

    public function test_o_down_para_quando_ha_tamanho_ou_valor_informado(): void
    {
        $id = $this->configuracao($this->fazenda(), ['area_pasto_ha' => 850]);
        $this->recusaDescer(self::MIGRACAO, '1 fazenda(s)');
        $this->assertEquals(850, $this->linha($id)->area_pasto_ha);
    }
}
