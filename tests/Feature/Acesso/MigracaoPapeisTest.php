<?php

namespace Tests\Feature\Acesso;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * DA2 (etapa 3), migração 4 (T37): papéis com começo e fim, `fazendas.apagada_em` e `eventos_dominio.usuario_id`
 * sobem, descem e sobem sem perder papel ativo, fazenda nem evento; a conferência para sem mudar nada.
 */
class MigracaoPapeisTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_08_100001_papeis_com_fim_e_autor.php';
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

    private function pessoa(string $nome): Usuario
    {
        return Usuario::create(['nome' => $nome, 'email' => strtolower($nome).'@exemplo.com']);
    }

    private function fazenda(string $nome): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'GO']);
    }

    private function evento(int $fazendaId, string $chave, ?int $usuarioId = null): EventoDominio
    {
        return EventoDominio::create(['tipo' => 'teste', 'fazenda_id' => $fazendaId, 'chave_idempotencia' => $chave, 'payload' => [], 'status_consequencia' => 'pendente', 'usuario_id' => $usuarioId]);
    }

    public function test_sobe_com_as_colunas_e_a_unique_dos_papeis(): void
    {
        $this->assertTrue(Schema::hasColumns('papeis', ['concedido_por_id', 'encerrado_em', 'encerrado_por_id', 'motivo_encerramento', 'ativo']));
        $this->assertTrue(Schema::hasColumns('fazendas', ['apagada_em', 'apagada_por_id']));
        $this->assertTrue(Schema::hasColumn('eventos_dominio', 'usuario_id'));

        $colunas = collect(Schema::getColumns('papeis'))->keyBy('name');
        $this->assertTrue($colunas['ativo']['nullable'], 'ativo aceita nulo (encerrado)');
        $this->assertTrue($colunas['encerrado_em']['nullable']);
        $this->assertTrue(collect(Schema::getColumns('eventos_dominio'))->keyBy('name')['usuario_id']['nullable']);

        $unique = $this->indice('papeis', 'papeis_usuario_id_fazenda_id_ativo_unique');
        $this->assertTrue($unique['unique']);
        $this->assertSame(['usuario_id', 'fazenda_id', 'ativo'], $unique['columns']);
    }

    public function test_o_papel_sem_o_campo_ativo_nasce_ativo(): void
    {
        $papel = Papel::create(['usuario_id' => $this->pessoa('Ana')->id, 'fazenda_id' => $this->fazenda('Boa Vista')->id, 'papel' => 'dono']);

        $this->assertTrue($papel->fresh()->ativo);
        $this->assertSame(1, Papel::ativos()->count());
    }

    public function test_o_banco_recusa_dois_papeis_ativos_da_mesma_pessoa_na_mesma_fazenda_e_aceita_encerrados_sem_limite(): void
    {
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');
        $encerrado = ['encerrado_em' => now(), 'ativo' => null, 'motivo_encerramento' => 'saiu'];

        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente'] + $encerrado);
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente'] + $encerrado);
        Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $this->assertSame(3, Papel::where('usuario_id', $ana->id)->count());

        try {
            Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);
            $this->fail('o segundo papel ativo da mesma pessoa e fazenda devia ser recusado pelo banco');
        } catch (QueryException) {
            $this->assertSame(3, Papel::where('usuario_id', $ana->id)->count());
        }
    }

    public function test_a_guarda_do_modelo_aceita_so_dono_e_gerente_e_o_par_ativo_e_encerrado(): void
    {
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');
        $base = ['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id];

        $recusas = [
            'papel fora da lista' => $base + ['papel' => 'vaqueiro'],
            'ativo false' => $base + ['papel' => 'dono', 'ativo' => false],
            'encerrado com ativo' => $base + ['papel' => 'dono', 'encerrado_em' => now()],
            'ativo nulo sem data' => $base + ['papel' => 'dono', 'ativo' => null],
            'motivo desconhecido' => $base + ['papel' => 'dono', 'ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'cansou'],
        ];
        foreach ($recusas as $caso => $dados) {
            try {
                Papel::create($dados);
                $this->fail("a guarda devia recusar: {$caso}");
            } catch (LogicException) {
                $this->assertSame(0, Papel::count(), $caso);
            }
        }

        foreach (['tirado', 'saiu', 'fazenda_apagada', 'papel_alterado'] as $i => $motivo) {
            Papel::create($base + ['papel' => 'gerente', 'ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => $motivo]);
        }
        $this->assertSame(4, Papel::count());
        $this->assertSame(0, Papel::ativos()->count());
    }

    public function test_a_guarda_tambem_vale_para_quem_muda_um_papel_que_ja_existe(): void
    {
        $papel = Papel::create(['usuario_id' => $this->pessoa('Ana')->id, 'fazenda_id' => $this->fazenda('Boa Vista')->id, 'papel' => 'gerente']);

        $this->assertThrows(fn () => $papel->fresh()->update(['papel' => 'vaqueiro']), LogicException::class);
        $this->assertThrows(fn () => $papel->fresh()->update(['encerrado_em' => now()]), LogicException::class);

        $papel->fresh()->update(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'tirado']);
        $this->assertNull($papel->fresh()->ativo);
        $this->assertSame('gerente', $papel->fresh()->papel);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_papel_ativo_fazenda_nem_evento(): void
    {
        $migracao = $this->migracao();
        $ana = $this->pessoa('Ana');
        $bia = $this->pessoa('Bia');
        $fazenda = $this->fazenda('Boa Vista');
        $ativo = Papel::create(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $saiu = Papel::create(['usuario_id' => $bia->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente', 'concedido_por_id' => $ana->id, 'ativo' => null, 'encerrado_em' => now(), 'encerrado_por_id' => $ana->id, 'motivo_encerramento' => 'tirado']);
        $this->evento($fazenda->id, 'sem-autor');
        $this->evento($fazenda->id, 'com-autor', $ana->id);

        // O sqlite refaz a tabela `fazendas` ao tirar a chave estrangeira; com linhas filhas, a conferência fica para o fim da transação.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        $migracao->down();
        $this->assertFalse(Schema::hasColumn('papeis', 'ativo'));
        $this->assertFalse(Schema::hasColumn('papeis', 'encerrado_em'));
        $this->assertFalse(Schema::hasColumn('papeis', 'concedido_por_id'));
        $this->assertFalse(Schema::hasColumn('fazendas', 'apagada_em'));
        $this->assertFalse(Schema::hasColumn('fazendas', 'apagada_por_id'));
        $this->assertFalse(Schema::hasColumn('eventos_dominio', 'usuario_id'));
        $this->assertNull($this->indice('papeis', 'papeis_usuario_id_fazenda_id_ativo_unique'));
        $this->assertNotNull($this->indice('papeis', 'papeis_usuario_id_fazenda_id_index'), 'o índice antigo continua');
        $this->assertSame('dono', DB::table('papeis')->where('id', $ativo->id)->value('papel'));
        $this->assertSame('Boa Vista', DB::table('fazendas')->where('id', $fazenda->id)->value('nome'));
        $this->assertSame(2, DB::table('eventos_dominio')->count());
        // O desenho antigo não guarda papel encerrado, e deixá-lo devolveria o acesso a quem foi tirado.
        $this->assertFalse(DB::table('papeis')->where('id', $saiu->id)->exists());
        $this->assertSame(1, DB::table('papeis')->count());

        $migracao->up();
        $this->assertTrue(Schema::hasColumn('papeis', 'ativo'));
        $this->assertSame(1, (int) DB::table('papeis')->where('id', $ativo->id)->value('ativo'), 'o papel que ficou volta ativo');
        $this->assertNull(DB::table('fazendas')->where('id', $fazenda->id)->value('apagada_em'));
        $this->assertSame(2, DB::table('eventos_dominio')->count());
        $this->assertNull(DB::table('eventos_dominio')->where('chave_idempotencia', 'com-autor')->value('usuario_id'), 'o autor não volta do que se perdeu ao descer');

        $migracao->down();
        $migracao->up();
        $this->assertNotNull($this->indice('papeis', 'papeis_usuario_id_fazenda_id_ativo_unique'));
        $this->assertSame('Boa Vista', DB::table('fazendas')->where('id', $fazenda->id)->value('nome'));
    }

    public function test_a_conferencia_para_sem_mudar_nada_quando_ha_papel_que_nao_e_dono_nem_gerente(): void
    {
        $migracao = $this->migracao();
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');
        $migracao->down();
        DB::table('papeis')->insert(['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'vaqueiro', 'created_at' => now(), 'updated_at' => now()]);

        try {
            $migracao->up();
            $this->fail('a conferência devia parar a migração');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('vaqueiro', $e->getMessage());
            $this->assertStringContainsString('nada foi mudado', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('papeis', 'ativo'));
        $this->assertFalse(Schema::hasColumn('fazendas', 'apagada_em'));
        $this->assertFalse(Schema::hasColumn('eventos_dominio', 'usuario_id'));
        $this->assertSame('vaqueiro', DB::table('papeis')->value('papel'));
    }

    public function test_a_conferencia_para_sem_mudar_nada_quando_a_mesma_pessoa_tem_duas_linhas_na_mesma_fazenda(): void
    {
        $migracao = $this->migracao();
        $ana = $this->pessoa('Ana');
        $fazenda = $this->fazenda('Boa Vista');
        $outra = $this->fazenda('Cerrado');
        $migracao->down();
        $agora = ['created_at' => now(), 'updated_at' => now()];
        DB::table('papeis')->insert([
            ['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono'] + $agora,
            ['usuario_id' => $ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente'] + $agora,
            ['usuario_id' => $ana->id, 'fazenda_id' => $outra->id, 'papel' => 'dono'] + $agora,
        ]);

        try {
            $migracao->up();
            $this->fail('a conferência devia parar a migração');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("pessoa {$ana->id} na fazenda {$fazenda->id}", $e->getMessage());
            $this->assertStringNotContainsString("na fazenda {$outra->id}", $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('papeis', 'ativo'));
        $this->assertSame(3, DB::table('papeis')->count());
    }

    public function test_o_modelo_da_fazenda_e_do_evento_conhecem_as_colunas_novas(): void
    {
        $ana = $this->pessoa('Ana');
        $viva = $this->fazenda('Viva');
        $morta = $this->fazenda('Morta');
        $morta->update(['apagada_em' => '2026-12-01 10:00:00', 'apagada_por_id' => $ana->id]);

        $this->assertSame([$viva->id], Fazenda::naoApagadas()->pluck('id')->all());
        $this->assertSame('2026-12-01', $morta->fresh()->apagada_em->toDateString());
        $this->assertSame($ana->id, $this->evento($viva->id, 'k1', $ana->id)->fresh()->usuario_id);
        $this->assertNull($this->evento($viva->id, 'k2')->fresh()->usuario_id);
    }
}
