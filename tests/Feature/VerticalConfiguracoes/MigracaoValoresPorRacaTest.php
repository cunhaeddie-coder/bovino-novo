<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\ValorDesmamaRaca;
use App\Support\TabelasDaFazenda;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.03: o valor de desmama por raça, uma linha por raça na fazenda. */
class MigracaoValoresPorRacaTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520003_valores_desmama_raca';

    private function valor(int $fazenda, string $raca, string $normalizada, float $macho, ?float $femea = null): ValorDesmamaRaca
    {
        return ValorDesmamaRaca::create(['fazenda_id' => $fazenda, 'raca' => $raca, 'raca_normalizada' => $normalizada, 'valor_macho' => $macho, 'valor_femea' => $femea]);
    }

    public function test_sobe_desce_e_sobe_com_as_outras_configuracoes_gravadas(): void
    {
        $id = $this->configuracao($this->fazenda(), ['valor_desmama_macho' => 2130, 'valor_desmama_femea' => 1870]);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasTable('valores_desmama_raca'));
        $this->migracao(self::MIGRACAO)->up();

        $this->assertTrue(Schema::hasTable('valores_desmama_raca'));
        $this->assertSame(0, ValorDesmamaRaca::count(), 'nasce em branco (INV-070)');
        $this->assertEquals(2130, $this->linha($id)->valor_desmama_macho);
        $this->assertEquals(1870, $this->linha($id)->valor_desmama_femea);
    }

    public function test_a_raca_e_unica_por_fazenda_no_banco(): void
    {
        $boa = $this->fazenda();
        $outra = $this->fazenda('Outra');
        $this->valor($boa, 'Nelore', 'nelore', 2130.10, 1870.20);
        $this->valor($boa, 'Angus', 'angus', 2450.30);
        $this->valor($outra, 'Nelore', 'nelore', 1990.40);

        $lida = ValorDesmamaRaca::where('fazenda_id', $boa)->where('raca_normalizada', 'nelore')->sole();
        $this->assertSame(['2130.10', '1870.20'], [$lida->valor_macho, $lida->valor_femea]);
        $this->assertNull(ValorDesmamaRaca::where('raca_normalizada', 'angus')->sole()->valor_femea);

        $this->expectException(QueryException::class);
        $this->valor($boa, 'NELORE', 'nelore', 2200);
    }

    public function test_o_down_para_com_valor_gravado(): void
    {
        $this->valor($this->fazenda(), 'Nelore', 'nelore', 2130);
        $this->recusaDescer(self::MIGRACAO, '1 valor(es)');
        $this->assertSame(1, ValorDesmamaRaca::count());
    }

    public function test_e_ajuste_da_fazenda_e_nao_impede_de_apaga_la(): void
    {
        $this->assertArrayHasKey('valores_desmama_raca', TabelasDaFazenda::NAO_CONTAM);
    }
}
