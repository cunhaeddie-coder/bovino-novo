<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\ConfiguracaoFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.02: as idades do rebanho e os dias até a inseminação nascem com 6, 10, 24 e 45 (PL1 = A, a exceção da INV-070). */
class MigracaoIdadesTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520002_idades_do_rebanho';

    private const PADRAO = ['desmama_de_meses' => 6, 'desmama_ate_meses' => 10, 'boi_aos_meses' => 24, 'dias_ate_inseminar' => 45];

    private function lidas(ConfiguracaoFazenda $c): array
    {
        return [
            'desmama_de_meses' => $c->desmama_de_meses, 'desmama_ate_meses' => $c->desmama_ate_meses,
            'boi_aos_meses' => $c->boi_aos_meses, 'dias_ate_inseminar' => $c->dias_ate_inseminar,
        ];
    }

    public function test_a_fazenda_nova_le_os_numeros_aprovados_e_o_resto_em_branco(): void
    {
        $fazenda = $this->fazenda();

        // Sem linha gravada.
        $this->assertSame(self::PADRAO, $this->lidas(ConfiguracaoFazenda::firstOrNew(['fazenda_id' => $fazenda])));

        // Com a linha que nasce de outra gravação.
        ConfiguracaoFazenda::create(['fazenda_id' => $fazenda, 'unidade_area' => 'hectare']);
        $lida = ConfiguracaoFazenda::sole();
        $this->assertSame(self::PADRAO, $this->lidas($lida));
        foreach (['area_total_ha', 'area_pasto_ha', 'area_outras_ha', 'valor_propriedade', 'valor_propriedade_mes'] as $campo) {
            $this->assertNull($lida->{$campo}, "{$campo} continua nascendo em branco (INV-070)");
        }
    }

    public function test_a_fazenda_que_ja_existia_recebe_os_numeros_na_migracao_e_o_down_tira_as_colunas(): void
    {
        $id = $this->configuracao($this->fazenda(), ['unidade_area' => 'hectare', 'valor_desmama_femea' => 1870]);

        $this->migracao(self::MIGRACAO)->down();
        foreach (array_keys(self::PADRAO) as $coluna) {
            $this->assertFalse(Schema::hasColumn('configuracoes_fazenda', $coluna), $coluna);
        }
        $this->migracao(self::MIGRACAO)->up();

        $linha = $this->linha($id);
        foreach (self::PADRAO as $coluna => $valor) {
            $this->assertSame($valor, (int) $linha->{$coluna}, $coluna);
        }
        $this->assertEquals(1870, $linha->valor_desmama_femea);
    }

    public function test_o_que_a_fazenda_grava_nao_volta_ao_padrao_e_o_down_para(): void
    {
        $fazenda = $this->fazenda();
        $mudadas = ['desmama_de_meses' => 7, 'desmama_ate_meses' => 11, 'boi_aos_meses' => 30, 'dias_ate_inseminar' => 180];
        ConfiguracaoFazenda::create(['fazenda_id' => $fazenda] + $mudadas);

        // Outra gravação, de outro assunto, não mexe nas idades.
        ConfiguracaoFazenda::sole()->fill(['unidade_area' => 'hectare'])->save();
        $this->assertSame($mudadas, $this->lidas(ConfiguracaoFazenda::sole()));

        $this->recusaDescer(self::MIGRACAO, '1 fazenda(s)');
        $this->assertSame($mudadas, $this->lidas(ConfiguracaoFazenda::sole()));
    }

    public function test_o_down_para_com_uma_idade_so_mudada(): void
    {
        foreach (self::PADRAO as $coluna => $valor) {
            DB::table('configuracoes_fazenda')->delete();
            $this->configuracao($this->fazenda("Fazenda {$coluna}"), [$coluna => $valor + 1]);
            $this->recusaDescer(self::MIGRACAO, '1 fazenda(s)');
        }
    }
}
