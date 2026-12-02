<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Lote;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA2 / T05: a migração de venda_animal.custo desce (a coluna some), e ao
 * subir preenche as vendas que já existiam, com custos diferentes.
 */
class MigracaoCustoPorAnimalTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_11_30_100001_alter_venda_animal_add_custo.php';
    }

    private function venda(int $fazenda, array $animais, float $cpv, ?int $originalId, string $chave): Venda
    {
        $venda = Venda::create([
            'fazenda_id' => $fazenda, 'venda_original_id' => $originalId, 'chave_idempotencia' => $chave,
            'animal_ids' => $animais, 'data_venda' => '2026-11-01 10:00:00', 'valor_bruto' => 5000,
            'cpv' => $cpv, 'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => 5000 - $cpv,
        ]);
        foreach ($animais as $animalId) {
            DB::table('venda_animal')->insert(['venda_id' => $venda->id, 'animal_id' => $animalId, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $venda;
    }

    private function custo(int $vendaId, int $animalId): ?float
    {
        $c = DB::table('venda_animal')->where('venda_id', $vendaId)->where('animal_id', $animalId)->value('custo');

        return $c === null ? null : round((float) $c, 2);
    }

    public function test_desce_semeia_vendas_antigas_sobe_e_preenche_os_custos(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        $this->assertFalse(Schema::hasColumn('venda_animal', 'custo'));

        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $barato = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1000, 'status' => 'vendido'])->id;
        $caro = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 3000, 'status' => 'vendido'])->id;
        $lote = Lote::create(['fazenda_id' => $fazenda, 'nome' => 'Lote de teste']);
        $l1 = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => 300, 'status' => 'vendido'])->id;
        $l2 = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => 300, 'status' => 'vendido'])->id;
        $l3 = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => 300, 'status' => 'vendido'])->id;
        $avulso = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 500, 'status' => 'vendido'])->id;

        $avulsas = $this->venda($fazenda, [$barato, $caro], 4000, null, 'v-avulsas');
        $correcao = $this->venda($fazenda, [$caro], 3000, $avulsas->id, 'c-avulsas');
        $mista = $this->venda($fazenda, [$l1, $l2, $l3, $avulso], 1500.00, null, 'v-mista');

        $migracao->up();

        $this->assertTrue(Schema::hasColumn('venda_animal', 'custo'));
        $this->assertSame(1000.00, $this->custo($avulsas->id, $barato));
        $this->assertSame(3000.00, $this->custo($avulsas->id, $caro));
        $this->assertSame(3000.00, $this->custo($correcao->id, $caro), 'correcao_herda_o_custo_da_versao_corrigida');
        // Parte de lote do CPV = 1500 - 500 = 1000, em 3 animais; o último absorve o centavo.
        $this->assertSame(333.33, $this->custo($mista->id, $l1));
        $this->assertSame(333.33, $this->custo($mista->id, $l2));
        $this->assertSame(333.34, $this->custo($mista->id, $l3));
        $this->assertSame(500.00, $this->custo($mista->id, $avulso));
    }

    public function test_descer_a_migracao_nao_perde_nenhuma_venda(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $a = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 700, 'status' => 'vendido'])->id;
        $venda = $this->venda($fazenda, [$a], 700, null, 'v1');

        $this->migracao()->down();

        $this->assertFalse(Schema::hasColumn('venda_animal', 'custo'));
        $this->assertSame(1, DB::table('venda_animal')->where('venda_id', $venda->id)->count());
    }
}
