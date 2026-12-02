<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Fazenda;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA11, passo 1: a migração 2026_12_04_100001_lote_sem_custo só acrescenta,
 * dá custo próprio ao animal de lote, marca as vendas antigas e desce de
 * verdade (recalculando as duas colunas antigas dos animais, sem anular custo).
 */
class MigracaoLoteSemCustoTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private function migracao()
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

    private function loteAntigo(int $qtd, float $custo): int
    {
        return DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'qtd_animais' => $qtd, 'custo_aquisicao' => $custo, 'created_at' => now(), 'updated_at' => now()]);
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

    private function venda(array $animais, array $custos, ?int $originalId = null, string $chave = 'v'): int
    {
        $id = DB::table('vendas')->insertGetId([
            'fazenda_id' => $this->fazenda, 'venda_original_id' => $originalId, 'chave_idempotencia' => $chave,
            'animal_ids' => json_encode($animais), 'data_venda' => '2026-11-01 10:00:00', 'valor_bruto' => 5000,
            'cpv' => array_sum($custos), 'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => 5000 - array_sum($custos),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($animais as $i => $animal) {
            DB::table('venda_animal')->insert(['venda_id' => $id, 'animal_id' => $animal, 'custo' => $custos[$i], 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** O banco como estava antes da migração: sem nome, sem desfeito_em, colunas antigas obrigatórias. */
    private function descer(): void
    {
        // A 2ª migração desce antes da 1ª: ela devolve as duas colunas que a 1ª altera.
        $this->migracao2()->down();
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('lotes', 'nome'));
        $this->assertFalse(Schema::hasColumn('lotes', 'desfeito_em'));
        $this->assertFalse(Schema::hasTable('lote_historico'));
        $this->assertFalse(Schema::hasColumn('venda_animal', 'custo_era_media_do_lote'));
        $this->assertTrue(Schema::hasColumn('lotes', 'qtd_animais'));
        $this->assertTrue(Schema::hasColumn('lotes', 'custo_aquisicao'));

        // As duas colunas voltaram a ser obrigatórias.
        try {
            DB::table('lotes')->insert(['fazenda_id' => $this->fazenda, 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('lote sem qtd_animais e custo_aquisicao devia ser recusado depois de descer');
        } catch (QueryException) {
        }
    }

    public function test_sobe_duas_vezes_sem_erro_de_coluna_duplicada(): void
    {
        $this->descer();
        $this->migracao()->up();
        $this->migracao()->up();

        $this->assertTrue(Schema::hasColumn('lotes', 'nome'));
        $this->assertTrue(Schema::hasTable('lote_historico'));
    }

    public function test_sobe_acrescentando_e_deixando_as_colunas_antigas_anulaveis(): void
    {
        // Só a 1ª migração aplicada: o banco do fim do passo 1.
        $this->migracao2()->down();

        $this->assertTrue(Schema::hasColumn('lotes', 'nome'));
        $this->assertTrue(Schema::hasColumn('lotes', 'desfeito_em'));
        $this->assertTrue(Schema::hasTable('lote_historico'));
        $this->assertTrue(Schema::hasColumn('venda_animal', 'custo_era_media_do_lote'));
        $this->assertTrue(Schema::hasColumn('lotes', 'qtd_animais'), 'as_colunas_antigas_ficam_ate_a_2a_migracao');
        $this->assertTrue(Schema::hasColumn('lotes', 'custo_aquisicao'));

        // O código novo cria lote sem as duas colunas.
        $id = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Lote novo', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(DB::table('lotes')->where('id', $id)->value('qtd_animais'));
    }

    public function test_lote_da_homologacao_de_4000_com_2_animais_vira_lote_id_e_2000_cada(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(2, 4000.00);
        $a1 = $this->animal($lote, null);
        $a2 = $this->animal($lote, null);

        $this->migracao()->up();

        $this->assertSame("Lote {$lote}", DB::table('lotes')->where('id', $lote)->value('nome'));
        $this->assertSame(2000.00, $this->custo($a1));
        $this->assertSame(2000.00, $this->custo($a2));
        $this->assertNull(DB::table('lotes')->where('id', $lote)->value('desfeito_em'));
        $this->assertEquals(4000.00, DB::table('lotes')->where('id', $lote)->value('custo_aquisicao'), 'a_coluna_antiga_nao_e_mexida');
    }

    public function test_centavo_vai_para_o_ativo_de_maior_id_e_a_soma_bate_com_o_custo_do_lote(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(3, 1000.00);
        $ids = [$this->animal($lote, null), $this->animal($lote, null), $this->animal($lote, null)];

        $this->migracao()->up();

        $this->assertSame([333.33, 333.33, 333.34], array_map(fn ($id) => $this->custo($id), $ids));
    }

    public function test_lote_inconsistente_divide_sem_acerto_de_centavos(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(3, 1000.00);
        $ids = [$this->animal($lote, null), $this->animal($lote, null)]; // 2 ativos para qtd_animais 3

        $this->migracao()->up();

        $this->assertSame([333.33, 333.33], array_map(fn ($id) => $this->custo($id), $ids));
    }

    public function test_vendido_leva_o_custo_gravado_na_versao_atual_da_venda_e_morto_leva_a_media(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(2, 4000.00);
        $ativo = $this->animal($lote, null);
        $vendido = $this->animal($lote, null, 'vendido');
        $vendidoCorrigido = $this->animal($lote, null, 'vendido');
        $morto = $this->animal($lote, null, 'morto');
        $this->venda([$vendido, $vendidoCorrigido], [2000.00, 1500.00], null, 'v1');
        $original = $this->venda([$vendidoCorrigido], [1700.00], null, 'v2');
        $this->venda([$vendidoCorrigido], [1800.00], $original, 'v2-corr');

        $this->migracao()->up();

        $this->assertSame(2000.00, $this->custo($vendido));
        $this->assertSame(1800.00, $this->custo($vendidoCorrigido), 'vale_a_versao_atual_da_venda');
        $this->assertSame(2000.00, $this->custo($morto), 'estimativa: custo do lote por qtd_animais');
        $this->assertSame(2000.00, $this->custo($ativo));
    }

    public function test_vendas_antigas_de_animal_de_lote_ficam_marcadas_e_as_de_animal_sem_lote_nao(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(1, 2000.00);
        $doLote = $this->animal($lote, null, 'vendido');
        $avulso = $this->animal(null, 500.00, 'vendido');
        $venda = $this->venda([$doLote, $avulso], [2000.00, 500.00]);

        $this->migracao()->up();

        $linhas = DB::table('venda_animal')->where('venda_id', $venda)->pluck('custo_era_media_do_lote', 'animal_id');
        $this->assertTrue((bool) $linhas[$doLote]);
        $this->assertFalse((bool) $linhas[$avulso]);
        $this->assertEquals(2500.00, DB::table('vendas')->where('id', $venda)->value('cpv'), 'nenhum_valor_de_venda_muda');
    }

    public function test_animal_que_ja_tem_custo_nao_e_mexido(): void
    {
        $this->descer();
        $lote = $this->loteAntigo(2, 5270.00);
        $a = $this->animal($lote, 1850.00);
        $b = $this->animal($lote, 3420.00);

        $this->migracao()->up();

        $this->assertSame([1850.00, 3420.00], [$this->custo($a), $this->custo($b)]);
    }

    public function test_desce_recalcula_as_colunas_dos_animais_ativos_e_nao_anula_custo_nenhum(): void
    {
        // Lote da regra nova, criado sem as colunas antigas, custos diferentes.
        $lote = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Garrotes', 'created_at' => now(), 'updated_at' => now()]);
        $a = $this->animal($lote, 1850.00);
        $b = $this->animal($lote, 3420.00);
        $vendido = $this->animal($lote, 999.00, 'vendido');
        $vazio = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Vazio', 'created_at' => now(), 'updated_at' => now()]);

        $this->descer();

        $this->assertSame(2, (int) DB::table('lotes')->where('id', $lote)->value('qtd_animais'), 'so_os_ativos');
        $this->assertEquals(5270.00, DB::table('lotes')->where('id', $lote)->value('custo_aquisicao'));
        $this->assertSame(0, (int) DB::table('lotes')->where('id', $vazio)->value('qtd_animais'));
        $this->assertSame([1850.00, 3420.00, 999.00], [$this->custo($a), $this->custo($b), $this->custo($vendido)], 'descer_nao_anula_custo');

        $this->migracao()->up();

        $this->assertSame([1850.00, 3420.00, 999.00], [$this->custo($a), $this->custo($b), $this->custo($vendido)], 'subir_de_novo_nao_muda_custo');
        $this->assertSame('Lote '.$lote, DB::table('lotes')->where('id', $lote)->value('nome'), 'o_nome_se_perde_ao_descer_e_volta_como_Lote_id');
    }

    public function test_desce_com_historico_gravado_e_sobe_de_novo(): void
    {
        $lote = DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Garrotes', 'created_at' => now(), 'updated_at' => now()]);
        $usuario = DB::table('usuarios')->insertGetId(['nome' => 'José', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lote_historico')->insert([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'usuario_id' => $usuario, 'tipo' => 'criado',
            'animal_ids' => '[]', 'chave_idempotencia' => 'k', 'created_at' => now(),
        ]);

        $this->descer();
        $this->migracao()->up();

        $this->assertTrue(Schema::hasTable('lote_historico'));
        $this->assertSame(0, DB::table('lote_historico')->count());
    }
}
