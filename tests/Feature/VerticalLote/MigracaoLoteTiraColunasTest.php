<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Fazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA11, passo 2: a migração 2026_12_04_100002_lotes_tira_colunas_antigas tira
 * lotes.qtd_animais e lotes.custo_aquisicao e desce de verdade (devolve as duas,
 * anuláveis, calculadas dos animais ativos, sem mexer em custo de animal).
 */
class MigracaoLoteTiraColunasTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private function migracao1()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_100001_lote_sem_custo.php';
    }

    private function migracao2()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_100002_lotes_tira_colunas_antigas.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
    }

    private function animal(?int $lote, ?float $custo, string $status = 'ativo'): int
    {
        return DB::table('animais')->insertGetId([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'custo_aquisicao' => $custo, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function custo(int $animal): ?float
    {
        $c = DB::table('animais')->where('id', $animal)->value('custo_aquisicao');

        return $c === null ? null : round((float) $c, 2);
    }

    private function loteNovo(string $nome): int
    {
        return DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_depois_de_subir_as_duas_colunas_nao_existem(): void
    {
        $this->assertFalse(Schema::hasColumn('lotes', 'qtd_animais'));
        $this->assertFalse(Schema::hasColumn('lotes', 'custo_aquisicao'));
        $this->assertTrue(Schema::hasColumn('lotes', 'nome'));
        $this->assertTrue(Schema::hasColumn('lotes', 'desfeito_em'));
    }

    public function test_sobe_desce_e_sobe(): void
    {
        $lote = $this->loteNovo('Garrotes');
        $a = $this->animal($lote, 1850.00);
        $b = $this->animal($lote, 3420.00);
        $vendido = $this->animal($lote, 999.00, 'vendido');

        $this->migracao2()->down();

        $this->assertTrue(Schema::hasColumn('lotes', 'qtd_animais'));
        $this->assertTrue(Schema::hasColumn('lotes', 'custo_aquisicao'));
        $this->assertSame(2, (int) DB::table('lotes')->where('id', $lote)->value('qtd_animais'), 'so_os_ativos');
        $this->assertEquals(5270.00, DB::table('lotes')->where('id', $lote)->value('custo_aquisicao'));
        // Anuláveis: o código do PR 4 cria lote sem elas.
        $novo = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Sem colunas', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(DB::table('lotes')->where('id', $novo)->value('qtd_animais'));

        $this->migracao2()->up();

        $this->assertFalse(Schema::hasColumn('lotes', 'qtd_animais'));
        $this->assertFalse(Schema::hasColumn('lotes', 'custo_aquisicao'));
        $this->assertSame('Garrotes', DB::table('lotes')->where('id', $lote)->value('nome'));
        $this->assertSame([1850.00, 3420.00, 999.00], [$this->custo($a), $this->custo($b), $this->custo($vendido)]);
    }

    public function test_desce_as_duas_migracoes_na_ordem_inversa_e_sobe_as_duas_sem_mudar_custo(): void
    {
        $this->migracao2()->down();
        $this->migracao1()->down();
        $this->assertFalse(Schema::hasColumn('lotes', 'nome'));
        $this->assertTrue(Schema::hasColumn('lotes', 'qtd_animais'));

        // Lote da homologação: R$ 4.000,00, 2 animais sem custo próprio.
        $homologacao = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'qtd_animais' => 2, 'custo_aquisicao' => 4000.00, 'created_at' => now(), 'updated_at' => now()]);
        $h1 = $this->animal($homologacao, null);
        $h2 = $this->animal($homologacao, null);
        // Lote com custo próprio diferente em cada animal.
        $proprio = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'qtd_animais' => 2, 'custo_aquisicao' => 5270.00, 'created_at' => now(), 'updated_at' => now()]);
        $p1 = $this->animal($proprio, 1850.00);
        $p2 = $this->animal($proprio, 3420.00);

        $this->migracao1()->up();
        $this->migracao2()->up();

        $this->assertFalse(Schema::hasColumn('lotes', 'qtd_animais'));
        $this->assertFalse(Schema::hasColumn('lotes', 'custo_aquisicao'));
        $this->assertSame([2000.00, 2000.00], [$this->custo($h1), $this->custo($h2)]);
        $this->assertSame([1850.00, 3420.00], [$this->custo($p1), $this->custo($p2)]);
        $this->assertSame("Lote {$homologacao}", DB::table('lotes')->where('id', $homologacao)->value('nome'));
    }
}
