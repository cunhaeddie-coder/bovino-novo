<?php

namespace Tests\Feature\VerticalFornecedor;

use App\Models\Arrendamento;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA2 (etapa 2, 02/12/2026): a migração do fornecedor da fazenda sobe, desce
 * e sobe sem perder fornecedor, o banco segura a chave repetida na mesma
 * fazenda e o escopo daFazenda separa dono, arquivado e os outros tipos.
 */
class MigracaoFornecedorTest extends TestCase
{
    use RefreshDatabase;

    private const COLUNAS = ['fazenda_dona_id', 'telefone', 'documento', 'arquivado_em', 'chave_idempotencia'];

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_02_100001_alter_fornecedores_add_fazenda_dona.php';
    }

    private function fazenda(string $nome = 'Fazenda A'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'MT']);
    }

    private function indice(string $nome): ?array
    {
        foreach (Schema::getIndexes('fornecedores') as $indice) {
            if ($indice['name'] === $nome) {
                return $indice;
            }
        }

        return null;
    }

    public function test_sobe_com_as_colunas_e_os_indices_da_da2(): void
    {
        foreach (self::COLUNAS as $coluna) {
            $this->assertTrue(Schema::hasColumn('fornecedores', $coluna), $coluna);
        }

        $unico = $this->indice('fornecedores_fazenda_dona_id_chave_idempotencia_unique');
        $this->assertNotNull($unico);
        $this->assertTrue($unico['unique']);
        $this->assertSame(['fazenda_dona_id', 'chave_idempotencia'], $unico['columns']);

        $lista = $this->indice('fornecedores_fazenda_dona_id_arquivado_em_index');
        $this->assertNotNull($lista);
        $this->assertFalse($lista['unique']);
        $this->assertSame(['fazenda_dona_id', 'arquivado_em'], $lista['columns']);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_fornecedor(): void
    {
        $migracao = $this->migracao();
        $fazenda = $this->fazenda();
        $generico = Fornecedor::genericoDeAnimalRecebido();
        $ponte = Fornecedor::create(['nome' => 'Ponte', 'fazenda_id' => $fazenda->id]);
        $antigo = Fornecedor::create(['nome' => 'Geral antigo']);
        $dele = Fornecedor::create(['nome' => 'Da fazenda', 'fazenda_dona_id' => $fazenda->id, 'telefone' => '65999990000', 'documento' => '12345678909']);

        $migracao->down();
        foreach (self::COLUNAS as $coluna) {
            $this->assertFalse(Schema::hasColumn('fornecedores', $coluna), $coluna);
        }
        $this->assertSame(4, DB::table('fornecedores')->count(), 'descer não apaga fornecedor');
        $this->assertSame($fazenda->id, (int) DB::table('fornecedores')->where('id', $ponte->id)->value('fazenda_id'));
        $this->assertNotNull(DB::table('fornecedores')->where('id', $generico->id)->value('chave_sistema'));

        $migracao->up();
        foreach (self::COLUNAS as $coluna) {
            $this->assertTrue(Schema::hasColumn('fornecedores', $coluna), $coluna);
        }
        $this->assertSame(4, DB::table('fornecedores')->count(), 'subir não apaga fornecedor');
        $this->assertNull(DB::table('fornecedores')->where('id', $antigo->id)->value('fazenda_dona_id'));
        $this->assertNull(DB::table('fornecedores')->where('id', $dele->id)->value('fazenda_dona_id'), 'a coluna volta vazia: o dono não é recuperável depois de descer');

        $migracao->down();
        $migracao->up();
        $this->assertNotNull($this->indice('fornecedores_fazenda_dona_id_chave_idempotencia_unique'));
        $this->assertNotNull($this->indice('fornecedores_fazenda_dona_id_arquivado_em_index'));
    }

    public function test_banco_recusa_a_mesma_chave_na_mesma_fazenda_e_aceita_em_outra_ou_nula(): void
    {
        $a = $this->fazenda('A');
        $b = $this->fazenda('B');
        $dados = fn (int $dona, ?string $chave) => ['nome' => 'F', 'fazenda_dona_id' => $dona, 'chave_idempotencia' => $chave];

        Fornecedor::forceCreate($dados($a->id, 'k1'));
        Fornecedor::forceCreate($dados($b->id, 'k1'));
        Fornecedor::forceCreate($dados($a->id, null));
        Fornecedor::forceCreate($dados($a->id, null));
        $this->assertSame(4, Fornecedor::count());

        $this->expectException(QueryException::class);
        Fornecedor::forceCreate($dados($a->id, 'k1'));
    }

    public function test_banco_recusa_dono_que_nao_existe(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $this->expectException(QueryException::class);
        Fornecedor::create(['nome' => 'F', 'fazenda_dona_id' => 999999]);
    }

    public function test_modelo_aceita_os_campos_da_da2_e_converte_o_arquivamento(): void
    {
        $fazenda = $this->fazenda();
        $fornecedor = Fornecedor::create([
            'nome' => 'Casa do Pasto', 'fazenda_dona_id' => $fazenda->id, 'telefone' => '65 99999-0000', 'documento' => '12345678909',
        ]);
        $fornecedor->forceFill(['arquivado_em' => '2026-12-02 10:00:00'])->save();

        $fresco = $fornecedor->fresh();
        $this->assertSame($fazenda->id, (int) $fresco->fazenda_dona_id);
        $this->assertSame('65 99999-0000', $fresco->telefone);
        $this->assertSame('12345678909', $fresco->documento);
        $this->assertInstanceOf(Carbon::class, $fresco->arquivado_em);
    }

    public function test_arquivamento_e_chave_nao_vem_de_formulario(): void
    {
        $fazenda = $this->fazenda();
        $fornecedor = Fornecedor::create(['nome' => 'F', 'fazenda_dona_id' => $fazenda->id, 'chave_idempotencia' => 'x', 'arquivado_em' => now()]);

        $this->assertNull($fornecedor->fresh()->chave_idempotencia);
        $this->assertNull($fornecedor->fresh()->arquivado_em);
    }

    public function test_escopo_da_fazenda_so_traz_os_do_dono_e_nao_arquivados(): void
    {
        $a = $this->fazenda('A');
        $b = $this->fazenda('B');
        $ativo = Fornecedor::create(['nome' => 'Ativo', 'fazenda_dona_id' => $a->id]);
        $arquivado = Fornecedor::create(['nome' => 'Arquivado', 'fazenda_dona_id' => $a->id]);
        $arquivado->forceFill(['arquivado_em' => now()])->save();
        Fornecedor::create(['nome' => 'De outra', 'fazenda_dona_id' => $b->id]);
        Fornecedor::create(['nome' => 'Ponte', 'fazenda_id' => $a->id]);
        Fornecedor::create(['nome' => 'Geral antigo']);
        Fornecedor::genericoDeAnimalRecebido();

        $this->assertSame([$ativo->id], Fornecedor::daFazenda($a->id)->pluck('id')->all());
        $this->assertSame(1, Fornecedor::daFazenda($b->id)->count());
    }

    public function test_relacao_arrendamentos(): void
    {
        $relacao = (new Fornecedor)->arrendamentos();

        $this->assertInstanceOf(HasMany::class, $relacao);
        $this->assertInstanceOf(Arrendamento::class, $relacao->getRelated());
    }
}
