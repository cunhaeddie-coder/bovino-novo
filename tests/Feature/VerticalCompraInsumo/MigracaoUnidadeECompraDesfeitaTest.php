<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\CompraInsumo;
use App\Models\CompraInsumoDesfeita;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * Acertos da etapa 2, DAc2 (migração A): a unidade do insumo e a compra de
 * insumo desfeita sobem, descem e sobem sem perder dado das tabelas antigas;
 * a guarda da unidade, o modelo que recusa alterar e apagar e o 8º membro da
 * obrigação financeira.
 */
class MigracaoUnidadeECompraDesfeitaTest extends TestCase
{
    use RefreshDatabase;

    private ?Usuario $usuario = null;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_200001_insumo_unidade_e_compra_desfeita.php';
    }

    private function fazenda(string $nome = 'Fazenda Boa Vista'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'MT']);
    }

    private function compra(Fazenda $fazenda, string $chave = 'c-1'): CompraInsumo
    {
        $fornecedor = Fornecedor::create(['nome' => 'Casa do Pasto', 'fazenda_dona_id' => $fazenda->id]);

        return CompraInsumo::create([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor->id, 'chave_idempotencia' => $chave,
            'data_compra' => '2026-12-01', 'valor_total' => 380,
        ]);
    }

    private function usuario(): Usuario
    {
        return $this->usuario ??= app(AuthService::class)->registrar('Marta', 'marta@fazenda.com', null, 'senha123');
    }

    private function desfeita(CompraInsumo $compra, string $chave = 'd-1'): CompraInsumoDesfeita
    {
        return CompraInsumoDesfeita::create([
            'fazenda_id' => $compra->fazenda_id, 'compra_insumo_id' => $compra->id,
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => $chave,
        ]);
    }

    private function indice(string $tabela, string $nome): ?array
    {
        foreach (Schema::getIndexes($tabela) as $indice) {
            if ($indice['name'] === $nome) {
                return $indice;
            }
        }

        return null;
    }

    public function test_sobe_com_a_coluna_a_tabela_e_os_indices(): void
    {
        $this->assertTrue(Schema::hasColumn('insumos', 'unidade'));
        $this->assertTrue(Schema::hasColumn('obrigacoes_financeiras', 'compra_insumo_desfeita_id'));
        $this->assertTrue(Schema::hasTable('compras_insumo_desfeitas'));
        foreach (['id', 'fazenda_id', 'compra_insumo_id', 'usuario_id', 'chave_idempotencia', 'created_at', 'updated_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('compras_insumo_desfeitas', $coluna), $coluna);
        }

        $porCompra = $this->indice('compras_insumo_desfeitas', 'compras_insumo_desfeitas_compra_insumo_id_unique');
        $this->assertNotNull($porCompra);
        $this->assertTrue($porCompra['unique']);

        $porChave = $this->indice('compras_insumo_desfeitas', 'compras_insumo_desfeitas_fazenda_id_chave_idempotencia_unique');
        $this->assertNotNull($porChave);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $porChave['columns']);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_insumo_nem_obrigacao(): void
    {
        $migracao = $this->migracao();
        $fazenda = $this->fazenda();
        $insumo = Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => 'Vermífugo', 'quantidade' => 12.5, 'valor_referencia' => 42, 'unidade' => 'frasco']);
        $compra = $this->compra($fazenda);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda->id, 'compra_insumo_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 380]);

        $migracao->down();
        $this->assertFalse(Schema::hasColumn('insumos', 'unidade'));
        $this->assertFalse(Schema::hasColumn('obrigacoes_financeiras', 'compra_insumo_desfeita_id'));
        $this->assertFalse(Schema::hasTable('compras_insumo_desfeitas'));
        $this->assertSame(1, DB::table('insumos')->count(), 'descer não apaga insumo');
        $this->assertSame('12.50', number_format((float) DB::table('insumos')->where('id', $insumo->id)->value('quantidade'), 2, '.', ''));
        $this->assertSame(1, DB::table('obrigacoes_financeiras')->count(), 'descer não apaga obrigação');
        $this->assertSame(1, DB::table('compras_insumo')->count());

        $migracao->up();
        $this->assertTrue(Schema::hasColumn('insumos', 'unidade'));
        $this->assertNull(DB::table('insumos')->where('id', $insumo->id)->value('unidade'), 'a unidade volta vazia depois de descer');
        $this->assertNull(DB::table('obrigacoes_financeiras')->where('id', $obrigacao->id)->value('compra_insumo_desfeita_id'));
        $this->assertSame(0, DB::table('compras_insumo_desfeitas')->count());

        $migracao->down();
        $migracao->up();
        $this->assertTrue(Schema::hasTable('compras_insumo_desfeitas'));
        $this->assertNotNull($this->indice('compras_insumo_desfeitas', 'compras_insumo_desfeitas_compra_insumo_id_unique'));
    }

    public function test_insumo_antigo_fica_sem_unidade_e_a_guarda_recusa_valor_fora_da_lista(): void
    {
        $fazenda = $this->fazenda();
        $antigo = Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => 'Sal antigo', 'quantidade' => 3]);
        $this->assertNull($antigo->fresh()->unidade);

        foreach (['dose', 'ml', 'litro', 'kg', 'saco', 'frasco', 'unidade', 'm'] as $i => $unidade) {
            $insumo = Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => "Item {$i}", 'quantidade' => 1, 'unidade' => $unidade]);
            $this->assertSame($unidade, $insumo->fresh()->unidade);
        }

        $this->expectException(LogicException::class);
        Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => 'Arame', 'quantidade' => 1, 'unidade' => 'metro']);
    }

    public function test_guarda_da_unidade_vale_tambem_na_atualizacao(): void
    {
        $fazenda = $this->fazenda();
        $insumo = Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => 'Ração', 'quantidade' => 8, 'unidade' => 'saco']);

        $this->expectException(LogicException::class);
        $insumo->update(['unidade' => 'tonelada']);
    }

    public function test_compra_desfeita_grava_e_recusa_alterar_e_apagar(): void
    {
        $fazenda = $this->fazenda();
        $compra = $this->compra($fazenda);
        $desfeita = $this->desfeita($compra);

        $this->assertSame($desfeita->id, $compra->desfeita->id);
        $this->assertInstanceOf(HasOne::class, $compra->desfeita());

        try {
            $desfeita->update(['chave_idempotencia' => 'outra']);
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame('d-1', $desfeita->fresh()->chave_idempotencia);
        }

        try {
            $desfeita->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->assertSame(1, CompraInsumoDesfeita::count());
        }

        try {
            CompraInsumoDesfeita::query()->update(['chave_idempotencia' => 'x']);
            $this->fail('update em massa devia ser recusado');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        CompraInsumoDesfeita::query()->delete();
    }

    public function test_banco_recusa_desfazer_a_mesma_compra_duas_vezes_e_a_mesma_chave_na_fazenda(): void
    {
        $fazenda = $this->fazenda();
        $compra = $this->compra($fazenda, 'c-1');
        $outra = $this->compra($fazenda, 'c-2');
        $this->desfeita($compra, 'k1');

        try {
            $this->desfeita($compra, 'k2');
            $this->fail('a mesma compra não se desfaz duas vezes');
        } catch (QueryException) {
        }

        $this->expectException(QueryException::class);
        $this->desfeita($outra, 'k1');
    }

    public function test_obrigacao_desfeita_e_o_oitavo_membro_sempre_a_receber(): void
    {
        $fazenda = $this->fazenda();
        $compra = $this->compra($fazenda);
        $desfeita = $this->desfeita($compra);

        $obrigacao = ObrigacaoFinanceira::create([
            'fazenda_id' => $fazenda->id, 'compra_insumo_desfeita_id' => $desfeita->id, 'direcao' => 'a_receber', 'valor' => 380,
        ]);
        $this->assertSame($desfeita->id, $obrigacao->fresh()->compraInsumoDesfeita->id);

        try {
            ObrigacaoFinanceira::create(['fazenda_id' => $fazenda->id, 'compra_insumo_desfeita_id' => $desfeita->id, 'direcao' => 'a_pagar', 'valor' => 380]);
            $this->fail('a_pagar com compra desfeita devia ser recusado');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        ObrigacaoFinanceira::create([
            'fazenda_id' => $fazenda->id, 'compra_insumo_id' => $compra->id, 'compra_insumo_desfeita_id' => $desfeita->id, 'direcao' => 'a_receber', 'valor' => 380,
        ]);
    }
}
