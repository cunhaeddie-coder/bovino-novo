<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA9 / T21: a migração preenche tipo_origem=comprado dos animais que têm item
 * de compra e origem nula, sem tocar nos outros. O down() não desfaz (dado
 * derivado de fato gravado) e a migração desce e sobe sem erro.
 */
class MigracaoOrigemCompradoTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_03_100001_preencher_origem_dos_animais_comprados.php';
    }

    private function animal(int $fazenda, float $custo, ?string $origem): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'tipo_origem' => $origem]);
    }

    public function test_preenche_so_o_animal_com_item_de_compra_e_origem_nula(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $outra = Fazenda::create(['nome' => 'Fazenda B', 'estado' => 'MT'])->id;
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;
        $compra = Compra::create(['fazenda_id' => $fazenda, 'fornecedor_id' => $fornecedor, 'chave_idempotencia' => 'm-1', 'data_compra' => '2026-01-01', 'valor_total' => 3511.11]);

        $comprado1 = $this->animal($fazenda, 1234.56, null);
        $comprado2 = $this->animal($fazenda, 2276.55, null);
        $semItem = $this->animal($fazenda, 800, null);
        $nascido = $this->animal($fazenda, 0, 'nascido_na_fazenda');
        $patrimonio = $this->animal($outra, 4000, 'patrimonio_inicial');
        // Item de compra num animal que já tem outra origem: não se sobrescreve.
        $transferido = $this->animal($outra, 900, 'nascido_na_fazenda');
        foreach ([[$comprado1, 1234.56], [$comprado2, 2276.55], [$transferido, 900]] as [$a, $v]) {
            CompraItem::create(['compra_id' => $compra->id, 'animal_id' => $a->id, 'valor' => $v]);
        }

        $this->migracao()->up();

        $this->assertSame('comprado', $comprado1->fresh()->tipo_origem);
        $this->assertSame('comprado', $comprado2->fresh()->tipo_origem);
        $this->assertNull($semItem->fresh()->tipo_origem);
        $this->assertSame('nascido_na_fazenda', $nascido->fresh()->tipo_origem);
        $this->assertSame('patrimonio_inicial', $patrimonio->fresh()->tipo_origem);
        $this->assertSame('nascido_na_fazenda', $transferido->fresh()->tipo_origem);

        $this->migracao()->up();
        $this->assertSame(2, Animal::where('tipo_origem', 'comprado')->count(), 'rodar de novo não muda nada');
    }

    public function test_desce_sem_erro_sem_desfazer_e_sobe_de_novo(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;
        $compra = Compra::create(['fazenda_id' => $fazenda, 'fornecedor_id' => $fornecedor, 'chave_idempotencia' => 'm-2', 'data_compra' => '2026-01-01', 'valor_total' => 1777.77]);
        $animal = $this->animal($fazenda, 1777.77, null);
        CompraItem::create(['compra_id' => $compra->id, 'animal_id' => $animal->id, 'valor' => 1777.77]);

        $migracao = $this->migracao();
        $migracao->up();
        $migracao->down();
        $this->assertSame('comprado', $animal->fresh()->tipo_origem, 'voltar não perde o dado');

        $animal->update(['tipo_origem' => null]);
        $migracao->up();
        $this->assertSame('comprado', $animal->fresh()->tipo_origem);
    }
}
