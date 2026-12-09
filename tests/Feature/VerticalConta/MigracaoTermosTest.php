<?php

namespace Tests\Feature\VerticalConta;

use App\Models\AceiteTermos;
use App\Models\Fazenda;
use App\Models\PedidoExclusao;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DA2 (etapa 3, 07/12/2026), migração 3: termos, pedido de exclusão e quem criou
 * a fazenda sobem, descem e sobem sem perder fazenda.
 */
class MigracaoTermosTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_07_100001_termos_cadastro_e_fazenda.php';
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

    private function usuario(): Usuario
    {
        return Usuario::create(['nome' => 'Ana', 'email' => 'ana@exemplo.com']);
    }

    private function aceite(int $usuarioId, string $versao = '2026-12-homologacao'): array
    {
        return [
            'usuario_id' => $usuarioId, 'versao' => $versao, 'hash_termos' => str_repeat('a', 64),
            'hash_privacidade' => str_repeat('b', 64), 'aceito_em' => now(),
        ];
    }

    public function test_sobe_com_as_tabelas_as_colunas_e_os_indices(): void
    {
        $this->assertTrue(Schema::hasTable('aceites_termos'));
        $this->assertTrue(Schema::hasTable('pedidos_exclusao'));
        $this->assertTrue(Schema::hasColumns('fazendas', ['criada_por_id', 'chave_idempotencia']));

        $aceite = $this->indice('aceites_termos', 'aceites_termos_usuario_id_versao_unique');
        $this->assertTrue($aceite['unique']);
        $this->assertSame(['usuario_id', 'versao'], $aceite['columns']);
        $pedido = $this->indice('pedidos_exclusao', 'pedidos_exclusao_usuario_id_index');
        $this->assertSame(['usuario_id'], $pedido['columns']);
        $fazenda = $this->indice('fazendas', 'fazendas_criada_por_id_chave_idempotencia_unique');
        $this->assertTrue($fazenda['unique']);
        $this->assertSame(['criada_por_id', 'chave_idempotencia'], $fazenda['columns']);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_fazenda(): void
    {
        $migracao = $this->migracao();
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa', 'estado' => 'MT']);

        $migracao->down();
        $this->assertFalse(Schema::hasTable('aceites_termos'));
        $this->assertFalse(Schema::hasTable('pedidos_exclusao'));
        $this->assertFalse(Schema::hasColumn('fazendas', 'criada_por_id'));
        $this->assertFalse(Schema::hasColumn('fazendas', 'chave_idempotencia'));
        $this->assertNull($this->indice('fazendas', 'fazendas_criada_por_id_chave_idempotencia_unique'));
        $this->assertSame('Fazenda Boa', DB::table('fazendas')->where('id', $fazenda->id)->value('nome'));

        $migracao->up();
        $this->assertTrue(Schema::hasTable('aceites_termos'));
        $this->assertTrue(Schema::hasTable('pedidos_exclusao'));
        $this->assertNull(DB::table('fazendas')->where('id', $fazenda->id)->value('criada_por_id'));
        $this->assertSame('Fazenda Boa', DB::table('fazendas')->where('id', $fazenda->id)->value('nome'));

        $migracao->down();
        $migracao->up();
        $this->assertNotNull($this->indice('fazendas', 'fazendas_criada_por_id_chave_idempotencia_unique'));
    }

    public function test_usuarios_genero_sobe_nula_para_a_conta_de_antes_desce_sem_perder_a_conta_e_sobe_de_novo(): void
    {
        $migracao = $this->migracao();
        $ana = $this->usuario();

        $this->assertTrue(Schema::hasColumn('usuarios', 'genero'));
        $this->assertNull(DB::table('usuarios')->where('id', $ana->id)->value('genero'));
        $this->assertNull($this->indice('usuarios', 'usuarios_genero_index'), 'a coluna não tem índice');

        $ana->forceFill(['genero' => 'feminino'])->save();
        $this->assertSame('feminino', DB::table('usuarios')->where('id', $ana->id)->value('genero'));

        $migracao->down();
        $this->assertFalse(Schema::hasColumn('usuarios', 'genero'));
        $this->assertSame('Ana', DB::table('usuarios')->where('id', $ana->id)->value('nome'));
        $this->assertSame('ana@exemplo.com', DB::table('usuarios')->where('id', $ana->id)->value('email'));

        $migracao->up();
        $this->assertTrue(Schema::hasColumn('usuarios', 'genero'));
        $this->assertNull(DB::table('usuarios')->where('id', $ana->id)->value('genero'), 'o gênero escolhido se perde ao descer');
        $this->assertSame('Ana', DB::table('usuarios')->where('id', $ana->id)->value('nome'));
    }

    public function test_banco_recusa_o_mesmo_aceite_da_mesma_versao(): void
    {
        $usuario = $this->usuario();
        AceiteTermos::create($this->aceite($usuario->id));
        AceiteTermos::create($this->aceite($usuario->id, '2027-01'));

        $this->expectException(QueryException::class);
        AceiteTermos::create($this->aceite($usuario->id));
    }

    public function test_banco_recusa_a_mesma_chave_da_mesma_conta_mas_aceita_de_outra(): void
    {
        $ana = $this->usuario();
        $bia = Usuario::create(['nome' => 'Bia', 'email' => 'bia@exemplo.com']);
        Fazenda::create(['nome' => 'A', 'criada_por_id' => $ana->id, 'chave_idempotencia' => 'k1']);
        Fazenda::create(['nome' => 'B', 'criada_por_id' => $bia->id, 'chave_idempotencia' => 'k1']);
        // Sem dono ou sem chave (as fazendas de antes): NULL não colide.
        Fazenda::create(['nome' => 'C']);
        Fazenda::create(['nome' => 'D']);

        $this->expectException(QueryException::class);
        Fazenda::create(['nome' => 'E', 'criada_por_id' => $ana->id, 'chave_idempotencia' => 'k1']);
    }

    public function test_banco_recusa_usuario_que_nao_existe(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $this->expectException(QueryException::class);
        PedidoExclusao::create(['usuario_id' => 999999]);
    }

    public function test_pedido_de_exclusao_nasce_recebido_e_o_aceite_converte_a_data(): void
    {
        $usuario = $this->usuario();

        $pedido = PedidoExclusao::create(['usuario_id' => $usuario->id, 'motivo' => 'Não uso mais'])->fresh();
        $this->assertSame('recebido', $pedido->situacao);
        $this->assertSame('Não uso mais', $pedido->motivo);
        $this->assertNotNull($pedido->created_at);
        $this->assertTrue($pedido->usuario->is($usuario));

        $aceite = AceiteTermos::create($this->aceite($usuario->id))->fresh();
        $this->assertNotNull($aceite->aceito_em->toDateString());
        $this->assertNull($aceite->ip);
        $this->assertTrue($aceite->usuario->is($usuario));
    }
}
