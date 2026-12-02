<?php

namespace Tests\Feature\VerticalPatrimonioInicial;

use App\Models\Animal;
use App\Models\EntradaPatrimonioInicial;
use App\Models\EntradaPatrimonioInicialAnimal;
use App\Models\Fazenda;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA8 (E5): as tabelas do rebanho existente sobem, descem e sobem, e o banco
 * segura a chave de idempotência por fazenda e o animal em uma só entrada.
 */
class MigracaoPatrimonioInicialTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_02_110003_create_entradas_patrimonio_inicial_table.php';
    }

    private function fazenda(): Fazenda
    {
        return Fazenda::create(['nome' => 'Fazenda '.uniqid(), 'estado' => 'MT']);
    }

    private function entrada(Fazenda $fazenda, string $chave = 'chave-1'): EntradaPatrimonioInicial
    {
        return EntradaPatrimonioInicial::create([
            'fazenda_id' => $fazenda->id, 'usuario_id' => Usuario::create(['nome' => 'Dono '.uniqid()])->id,
            'data_referencia' => '2026-12-01', 'quantidade' => 2, 'valor_total_declarado' => 4000,
            'chave_idempotencia' => $chave,
        ]);
    }

    private function animal(Fazenda $fazenda): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => null, 'custo_aquisicao' => 2000, 'status' => 'ativo']);
    }

    public function test_desce_e_sobe_de_novo(): void
    {
        $migracao = $this->migracao();
        $this->assertTrue(Schema::hasTable('entradas_patrimonio_inicial'));
        $this->assertTrue(Schema::hasTable('entrada_patrimonio_inicial_animais'));

        $migracao->down();
        $this->assertFalse(Schema::hasTable('entradas_patrimonio_inicial'));
        $this->assertFalse(Schema::hasTable('entrada_patrimonio_inicial_animais'));

        $migracao->up();
        $this->assertTrue(Schema::hasTable('entradas_patrimonio_inicial'));
        $this->assertTrue(Schema::hasTable('entrada_patrimonio_inicial_animais'));
        foreach (['fazenda_id', 'usuario_id', 'data_referencia', 'quantidade', 'valor_total_declarado', 'chave_idempotencia'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('entradas_patrimonio_inicial', $coluna), $coluna);
        }
        foreach (['entrada_id', 'animal_id', 'valor_declarado', 'sexo_declarado', 'categoria_declarada', 'raca_declarada'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('entrada_patrimonio_inicial_animais', $coluna), $coluna);
        }
    }

    public function test_banco_recusa_a_mesma_chave_na_mesma_fazenda_e_aceita_em_outra(): void
    {
        $a = $this->fazenda();
        $b = $this->fazenda();
        $this->entrada($a, 'repetida');
        $this->entrada($b, 'repetida');

        $this->expectException(QueryException::class);
        $this->entrada($a, 'repetida');
    }

    public function test_banco_recusa_o_mesmo_animal_em_duas_entradas(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda);
        $dados = ['animal_id' => $animal->id, 'valor_declarado' => 2000, 'sexo_declarado' => 'femea', 'categoria_declarada' => 'vaca', 'raca_declarada' => 'Nelore'];
        EntradaPatrimonioInicialAnimal::create($dados + ['entrada_id' => $this->entrada($fazenda, 'c1')->id]);

        $this->expectException(QueryException::class);
        EntradaPatrimonioInicialAnimal::create($dados + ['entrada_id' => $this->entrada($fazenda, 'c2')->id]);
    }

    public function test_modelos_relacionam_e_convertem_decimal_e_data(): void
    {
        $fazenda = $this->fazenda();
        $entrada = $this->entrada($fazenda);
        $animal = $this->animal($fazenda);
        $item = EntradaPatrimonioInicialAnimal::create([
            'entrada_id' => $entrada->id, 'animal_id' => $animal->id, 'valor_declarado' => 2000,
            'sexo_declarado' => 'femea', 'categoria_declarada' => 'vaca', 'raca_declarada' => 'Nelore',
        ]);

        $entrada = $entrada->fresh();
        $this->assertSame('4000.00', $entrada->valor_total_declarado);
        $this->assertSame('2026-12-01', $entrada->data_referencia->toDateString());
        $this->assertSame($fazenda->id, $entrada->fazenda->id);
        $this->assertSame($item->id, $entrada->itens->first()->id);
        $this->assertSame($entrada->id, $item->entrada->id);
        $this->assertSame($animal->id, $item->animal->id);
        $this->assertSame('2000.00', $item->fresh()->valor_declarado);
        $this->assertSame(1, DB::table('entrada_patrimonio_inicial_animais')->count());
    }
}
