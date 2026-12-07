<?php

namespace Tests\Feature\VerticalConta;

use App\Models\EventoConta;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * DA2 (etapa 3, 07/12/2026), migração 1: e-mail da conta e histórico sobem,
 * descem e sobem sem perder usuário, e o histórico recusa alterar e apagar.
 */
class MigracaoContaTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_05_100001_conta_email_e_historico.php';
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

    private function usuario(string $email = 'ana@exemplo.com'): Usuario
    {
        return Usuario::create(['nome' => 'Ana', 'email' => $email]);
    }

    public function test_sobe_com_a_coluna_as_tabelas_e_os_indices(): void
    {
        $this->assertTrue(Schema::hasColumn('usuarios', 'email_confirmado_em'));
        $this->assertTrue(Schema::hasTable('links_da_conta'));
        $this->assertTrue(Schema::hasTable('eventos_conta'));

        $hash = $this->indice('links_da_conta', 'links_da_conta_token_hash_unique');
        $this->assertTrue($hash['unique']);
        $par = $this->indice('links_da_conta', 'links_da_conta_usuario_id_finalidade_index');
        $this->assertSame(['usuario_id', 'finalidade'], $par['columns']);
        $hist = $this->indice('eventos_conta', 'eventos_conta_usuario_id_id_index');
        $this->assertSame(['usuario_id', 'id'], $hist['columns']);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_usuario(): void
    {
        $migracao = $this->migracao();
        $usuario = $this->usuario();

        $migracao->down();
        $this->assertFalse(Schema::hasColumn('usuarios', 'email_confirmado_em'));
        $this->assertFalse(Schema::hasTable('links_da_conta'));
        $this->assertFalse(Schema::hasTable('eventos_conta'));
        $this->assertSame('ana@exemplo.com', DB::table('usuarios')->where('id', $usuario->id)->value('email'));

        $migracao->up();
        $this->assertTrue(Schema::hasColumn('usuarios', 'email_confirmado_em'));
        $this->assertTrue(Schema::hasTable('links_da_conta'));
        $this->assertTrue(Schema::hasTable('eventos_conta'));
        $this->assertNull(DB::table('usuarios')->where('id', $usuario->id)->value('email_confirmado_em'));

        $migracao->down();
        $migracao->up();
        $this->assertNotNull($this->indice('eventos_conta', 'eventos_conta_usuario_id_id_index'));
    }

    public function test_subir_poe_os_emails_que_ja_existem_em_minusculas_e_sem_espaco(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        DB::table('usuarios')->insert([
            ['nome' => 'A', 'email' => '  Ana@Exemplo.COM '],
            ['nome' => 'B', 'email' => null],
        ]);

        $migracao->up();

        $this->assertSame('ana@exemplo.com', DB::table('usuarios')->where('nome', 'A')->value('email'));
        $this->assertNull(DB::table('usuarios')->where('nome', 'B')->value('email'));
    }

    public function test_subir_para_sem_mudar_nada_se_a_normalizacao_repetiria_email(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        DB::table('usuarios')->insert([
            ['nome' => 'A', 'email' => 'ana@exemplo.com'],
            ['nome' => 'B', 'email' => ' Ana@Exemplo.com '],
            ['nome' => 'C', 'email' => 'cleo@exemplo.com'],
        ]);

        try {
            $migracao->up();
            $this->fail('a migração devia parar: dois e-mails viram o mesmo');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ana@exemplo.com', $e->getMessage());
            $this->assertStringNotContainsString('cleo@exemplo.com', $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('usuarios', 'email_confirmado_em'));
        $this->assertFalse(Schema::hasTable('links_da_conta'));
        $this->assertFalse(Schema::hasTable('eventos_conta'));
        $this->assertSame(' Ana@Exemplo.com ', DB::table('usuarios')->where('nome', 'B')->value('email'));
    }

    public function test_descer_nao_desfaz_as_minusculas(): void
    {
        $migracao = $this->migracao();
        $this->usuario('Bia@Exemplo.com');

        $migracao->down();

        $this->assertSame('bia@exemplo.com', DB::table('usuarios')->value('email'));
    }

    public function test_modelo_grava_o_email_em_minusculas_e_sem_espaco(): void
    {
        $usuario = $this->usuario('  Ana@Exemplo.COM ');
        $this->assertSame('ana@exemplo.com', $usuario->fresh()->email);

        $usuario->update(['email' => ' NOVO@Exemplo.com']);
        $this->assertSame('novo@exemplo.com', $usuario->fresh()->email);

        $this->assertNull(Usuario::create(['nome' => 'Sem e-mail', 'celular' => '65999990000'])->fresh()->email);
    }

    public function test_banco_recusa_o_mesmo_token_e_usuario_que_nao_existe(): void
    {
        $usuario = $this->usuario();
        $dados = fn (int $id, string $hash) => [
            'usuario_id' => $id, 'finalidade' => 'confirmar_email', 'email_destino' => 'ana@exemplo.com',
            'token_hash' => $hash, 'expira_em' => now()->addHour(),
        ];

        LinkDaConta::create($dados($usuario->id, str_repeat('a', 64)));

        try {
            LinkDaConta::create($dados($usuario->id, str_repeat('a', 64)));
            $this->fail('o token repetido devia ser recusado');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        $this->expectException(QueryException::class);
        LinkDaConta::create($dados(999999, str_repeat('b', 64)));
    }

    public function test_link_converte_as_datas_e_nao_mostra_o_hash(): void
    {
        $usuario = $this->usuario();
        $link = LinkDaConta::create([
            'usuario_id' => $usuario->id, 'finalidade' => 'redefinir_senha', 'email_destino' => 'ana@exemplo.com',
            'token_hash' => str_repeat('c', 64), 'expira_em' => '2026-12-07 10:00:00',
        ])->fresh();

        $this->assertSame('2026-12-07', $link->expira_em->toDateString());
        $this->assertNull($link->usado_em);
        $this->assertArrayNotHasKey('token_hash', $link->toArray());
        $this->assertTrue($link->usuario->is($usuario));
    }

    public function test_evento_da_conta_grava_e_recusa_alterar_e_apagar(): void
    {
        $usuario = $this->usuario();
        $evento = EventoConta::create([
            'usuario_id' => $usuario->id, 'autor_id' => null, 'tipo' => 'conta_criada',
            'dados' => ['email' => 'ana@exemplo.com'], 'ip' => '127.0.0.1', 'user_agent' => 'teste',
        ])->fresh();

        $this->assertSame(['email' => 'ana@exemplo.com'], $evento->dados);
        $this->assertNotNull($evento->created_at);
        $this->assertNull($evento->autor);

        try {
            $evento->update(['tipo' => 'outro']);
            $this->fail('alterar devia ser recusado');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $evento->delete();
            $this->fail('apagar devia ser recusado');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('conta_criada', $evento->fresh()->tipo);
    }
}
