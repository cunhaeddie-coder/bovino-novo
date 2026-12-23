<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\ConfiguracaoFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.04: a forma C, "tantos animais no lugar de tantos adultos", convertida do decimal de hoje. */
class MigracaoProporcaoTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520004_proporcao_das_categorias';

    /** @return array<string, array{float, int, int}> decimal, animais, cabeças */
    public static function conversoes(): array
    {
        return [
            '1,00' => [1.00, 1, 1],
            '0,75' => [0.75, 4, 3],
            '0,67' => [0.67, 3, 2],
            '0,50' => [0.50, 2, 1],
            '0,33' => [0.33, 3, 1],
            '0,25' => [0.25, 4, 1],
            '0,60 (Outra)' => [0.60, 5, 3],
            '0,35 (Outra)' => [0.35, 20, 7],
            '0,29 (Outra, sem divisor)' => [0.29, 100, 29],
            '0,57 (Outra, centésimos exatos)' => [0.57, 100, 57],
            '0,00' => [0.00, 1, 0],
        ];
    }

    #[DataProvider('conversoes')]
    public function test_converte_cada_decimal_no_bezerro_e_no_jovem_e_o_decimal_volta_igual(float $decimal, int $animais, int $cabecas): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $comBezerro = $this->configuracao($this->fazenda(), ['conta_bezerro' => $decimal, 'conta_jovem' => null]);
        $comJovem = $this->configuracao($this->fazenda('Outra'), ['conta_bezerro' => null, 'conta_jovem' => $decimal]);

        $this->migracao(self::MIGRACAO)->up();

        $b = $this->linha($comBezerro);
        $this->assertSame([$animais, $cabecas], [(int) $b->conta_bezerro_animais, (int) $b->conta_bezerro_cabecas]);
        $this->assertNull($b->conta_jovem_animais, 'o nulo continua nulo (INV-070)');
        $this->assertNull($b->conta_jovem_cabecas);
        $j = $this->linha($comJovem);
        $this->assertSame([$animais, $cabecas], [(int) $j->conta_jovem_animais, (int) $j->conta_jovem_cabecas]);
        $this->assertNull($j->conta_bezerro_animais);
        $this->assertNull($j->conta_bezerro_cabecas);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('configuracoes_fazenda', 'conta_bezerro_animais'));
        $this->assertFalse(Schema::hasColumn('configuracoes_fazenda', 'conta_jovem_cabecas'));
        $this->assertEqualsWithDelta($decimal, (float) $this->linha($comBezerro)->conta_bezerro, 1e-9);
        $this->assertNull($this->linha($comBezerro)->conta_jovem);
        $this->assertEqualsWithDelta($decimal, (float) $this->linha($comJovem)->conta_jovem, 1e-9);

        $this->migracao(self::MIGRACAO)->up();
        $this->assertSame($animais, (int) $this->linha($comBezerro)->conta_bezerro_animais);
    }

    public function test_as_duas_categorias_diferentes_na_mesma_linha_e_o_modelo_le_inteiros(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $this->configuracao($this->fazenda(), ['conta_bezerro' => 0.25, 'conta_jovem' => 0.67]);
        $this->migracao(self::MIGRACAO)->up();

        $lida = ConfiguracaoFazenda::sole();
        $this->assertSame([4, 1, 3, 2], [$lida->conta_bezerro_animais, $lida->conta_bezerro_cabecas, $lida->conta_jovem_animais, $lida->conta_jovem_cabecas]);
        $this->assertSame(['0.25', '0.67'], [$lida->conta_bezerro, $lida->conta_jovem]);
    }
}
