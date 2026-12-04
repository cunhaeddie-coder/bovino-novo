<?php

namespace Tests\Feature\VerticalConfiguracoes;

use App\Models\Fazenda;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DAp3, migração C (2026_12_04_300001_configuracoes_da_fazenda): sobe com as
 * três tabelas, desce e sobe sem tocar no que já existia, e o banco segura a
 * unicidade e a chave estrangeira. A linha da configuração nasce na primeira
 * gravação e nunca com valor (INV-070). Escrito antes da migração (PG06).
 */
class MigracaoConfiguracoesTest extends TestCase
{
    use RefreshDatabase;

    private const COLUNAS_CONFIGURACAO = [
        'id', 'fazenda_id', 'unidade_area', 'unidade_area_nome', 'unidade_area_hectares',
        'capacidade_estacao', 'meses_seca', 'conta_bezerro', 'conta_jovem', 'created_at', 'updated_at',
    ];

    private const COLUNAS_TIPOS = ['id', 'fazenda_id', 'nome', 'arquivado_em', 'created_at', 'updated_at'];

    private const COLUNAS_HISTORICO = ['id', 'fazenda_id', 'usuario_id', 'assunto', 'alteracoes', 'chave_idempotencia', 'created_at'];

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_300001_configuracoes_da_fazenda.php';
    }

    /** A migração D usa a tabela dos tipos (chave estrangeira): ela desce antes e sobe depois da C. */
    private function migracaoD()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_300002_piquetes_e_movimentos.php';
    }

    private function fazenda(string $nome = 'Fazenda A'): int
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'MT'])->id;
    }

    private function usuario(string $email = 'ana@boaesperanca.com'): int
    {
        return app(AuthService::class)->registrar('Ana Ribeiro', $email, null, 'senha123')->id;
    }

    /** O índice (ou a chave única) que cobre exatamente estas colunas, nesta ordem. */
    private function indice(string $tabela, array $colunas): ?array
    {
        foreach (Schema::getIndexes($tabela) as $indice) {
            if ($indice['columns'] === $colunas) {
                return $indice;
            }
        }

        return null;
    }

    private function descerAteAC(): void
    {
        $this->migracaoD()->down();
        $this->migracao()->down();
    }

    private function subirTudo(): void
    {
        $this->migracao()->up();
        $this->migracaoD()->up();
    }

    /** Sem as tabelas, um QueryException de "no such table" passaria por recusa do banco. */
    private function exigeTabelas(): void
    {
        foreach (['configuracoes_fazenda', 'tipos_pastagem', 'configuracao_fazenda_historico'] as $tabela) {
            $this->assertTrue(Schema::hasTable($tabela), $tabela);
        }
    }

    private function configuracao(int $fazenda, array $extra = []): int
    {
        return DB::table('configuracoes_fazenda')->insertGetId(array_merge(['fazenda_id' => $fazenda, 'created_at' => now(), 'updated_at' => now()], $extra));
    }

    public function test_sobe_com_as_tres_tabelas_e_as_colunas_da_dap3(): void
    {
        foreach ([
            'configuracoes_fazenda' => self::COLUNAS_CONFIGURACAO,
            'tipos_pastagem' => self::COLUNAS_TIPOS,
            'configuracao_fazenda_historico' => self::COLUNAS_HISTORICO,
        ] as $tabela => $colunas) {
            $this->assertTrue(Schema::hasTable($tabela), $tabela);
            foreach ($colunas as $coluna) {
                $this->assertTrue(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
            }
        }
    }

    public function test_sobe_com_as_unicidades_e_o_indice_da_lista(): void
    {
        $unica = $this->indice('configuracoes_fazenda', ['fazenda_id']);
        $this->assertNotNull($unica);
        $this->assertTrue($unica['unique']);

        $nome = $this->indice('tipos_pastagem', ['fazenda_id', 'nome']);
        $this->assertNotNull($nome);
        $this->assertTrue($nome['unique']);

        $lista = $this->indice('tipos_pastagem', ['fazenda_id', 'arquivado_em']);
        $this->assertNotNull($lista, 'Princípio 8: a lista da fazenda sem os arquivados');
        $this->assertFalse($lista['unique']);

        $chave = $this->indice('configuracao_fazenda_historico', ['fazenda_id', 'chave_idempotencia']);
        $this->assertNotNull($chave);
        $this->assertTrue($chave['unique']);
    }

    public function test_desce_sobe_e_desce_de_novo_sem_tocar_no_que_existia(): void
    {
        $fazenda = $this->fazenda();
        $usuario = $this->usuario();
        $outra = $this->fazenda('Fazenda B');
        $this->configuracao($fazenda, ['unidade_area' => 'hectare']);
        DB::table('tipos_pastagem')->insert(['fazenda_id' => $fazenda, 'nome' => 'Marandu', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('configuracao_fazenda_historico')->insert([
            'fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'assunto' => 'unidade_area',
            'alteracoes' => json_encode(['unidade_area' => [null, 'hectare']]), 'chave_idempotencia' => 'k1', 'created_at' => now(),
        ]);

        $this->descerAteAC();
        foreach (['configuracoes_fazenda', 'tipos_pastagem', 'configuracao_fazenda_historico'] as $tabela) {
            $this->assertFalse(Schema::hasTable($tabela), "{$tabela} sai ao descer");
        }
        $this->assertSame(2, DB::table('fazendas')->count(), 'descer não apaga fazenda');
        $this->assertSame(1, DB::table('usuarios')->count(), 'descer não apaga usuário');
        $this->assertNotNull(DB::table('fazendas')->where('id', $outra)->value('id'));

        $this->subirTudo();
        foreach (['configuracoes_fazenda', 'tipos_pastagem', 'configuracao_fazenda_historico'] as $tabela) {
            $this->assertTrue(Schema::hasTable($tabela), $tabela);
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} volta vazia: nada vem preenchido");
        }
        $this->assertSame(2, DB::table('fazendas')->count());

        $this->descerAteAC();
        $this->subirTudo();
        $this->assertNotNull($this->indice('tipos_pastagem', ['fazenda_id', 'nome']));
        $this->assertNotNull($this->indice('configuracoes_fazenda', ['fazenda_id']));
    }

    public function test_subir_de_novo_nao_duplica_nem_apaga_o_que_ja_esta_la(): void
    {
        $fazenda = $this->fazenda('Fazenda C');
        $usuario = $this->usuario('bia@serradourada.com');
        $this->configuracao($fazenda, ['unidade_area' => 'alqueire_mineiro', 'conta_bezerro' => 0.5]);
        DB::table('tipos_pastagem')->insert(['fazenda_id' => $fazenda, 'nome' => 'Tifton', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('configuracao_fazenda_historico')->insert([
            'fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'assunto' => 'categorias',
            'alteracoes' => json_encode(['conta_bezerro' => [null, 0.5]]), 'chave_idempotencia' => 'k9', 'created_at' => now(),
        ]);

        $this->migracao()->up();
        $this->migracaoD()->up();

        $this->exigeTabelas();
        $this->assertSame('alqueire_mineiro', DB::table('configuracoes_fazenda')->where('fazenda_id', $fazenda)->value('unidade_area'));
        $this->assertSame(1, DB::table('tipos_pastagem')->count());
        $this->assertSame(1, DB::table('configuracao_fazenda_historico')->count());
        $this->assertNotNull($this->indice('tipos_pastagem', ['fazenda_id', 'nome']));
    }

    public function test_a_linha_nasce_sem_valor_nenhum(): void
    {
        $id = $this->configuracao($this->fazenda());

        $linha = DB::table('configuracoes_fazenda')->where('id', $id)->first();
        foreach (['unidade_area', 'unidade_area_nome', 'unidade_area_hectares', 'capacidade_estacao', 'meses_seca', 'conta_bezerro', 'conta_jovem'] as $campo) {
            $this->assertNull($linha->{$campo}, "{$campo}: INV-070, nada preenchido");
        }
    }

    public function test_banco_guarda_hectares_com_4_casas_e_as_contas_com_2(): void
    {
        $id = $this->configuracao($this->fazenda(), [
            'unidade_area' => 'outra', 'unidade_area_nome' => 'Tarefa baiana', 'unidade_area_hectares' => 0.4356,
            'capacidade_estacao' => 'aguas_seca', 'meses_seca' => json_encode([5, 6, 7]),
            'conta_bezerro' => 0.25, 'conta_jovem' => 0.75,
        ]);

        $linha = DB::table('configuracoes_fazenda')->where('id', $id)->first();
        $this->assertEqualsWithDelta(0.4356, (float) $linha->unidade_area_hectares, 0.000001);
        $this->assertEqualsWithDelta(0.25, (float) $linha->conta_bezerro, 0.000001);
        $this->assertEqualsWithDelta(0.75, (float) $linha->conta_jovem, 0.000001);
        $this->assertSame([5, 6, 7], json_decode($linha->meses_seca, true));
    }

    public function test_banco_recusa_a_segunda_configuracao_da_mesma_fazenda(): void
    {
        $this->exigeTabelas();
        $a = $this->fazenda('A');
        $b = $this->fazenda('B');
        $this->configuracao($a);
        $this->configuracao($b);

        $this->expectException(QueryException::class);
        $this->configuracao($a);
    }

    public function test_banco_recusa_tipo_repetido_na_mesma_fazenda_e_aceita_em_outra(): void
    {
        $this->exigeTabelas();
        $a = $this->fazenda('A');
        $b = $this->fazenda('B');
        $tipo = fn (int $fazenda, string $nome) => DB::table('tipos_pastagem')->insert(['fazenda_id' => $fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now()]);

        $tipo($a, 'Mombaça');
        $tipo($b, 'Mombaça');
        $this->assertSame(2, DB::table('tipos_pastagem')->count());

        $this->expectException(QueryException::class);
        $tipo($a, 'Mombaça');
    }

    public function test_banco_recusa_a_mesma_chave_do_historico_na_mesma_fazenda_e_aceita_em_outra(): void
    {
        $this->exigeTabelas();
        $a = $this->fazenda('A');
        $b = $this->fazenda('B');
        $usuario = $this->usuario();
        $linha = fn (int $fazenda, string $chave) => DB::table('configuracao_fazenda_historico')->insert([
            'fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'assunto' => 'capacidade',
            'alteracoes' => json_encode(['capacidade_estacao' => [null, 'media_ano']]), 'chave_idempotencia' => $chave, 'created_at' => now(),
        ]);

        $linha($a, 'k1');
        $linha($b, 'k1');
        $this->assertSame(2, DB::table('configuracao_fazenda_historico')->count());

        $this->expectException(QueryException::class);
        $linha($a, 'k1');
    }

    public function test_banco_recusa_fazenda_que_nao_existe_em_cada_tabela(): void
    {
        $this->exigeTabelas();
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $recusou = 0;
        foreach ([
            fn () => $this->configuracao(999999),
            fn () => DB::table('tipos_pastagem')->insert(['fazenda_id' => 999999, 'nome' => 'X', 'created_at' => now(), 'updated_at' => now()]),
            fn () => DB::table('configuracao_fazenda_historico')->insert([
                'fazenda_id' => 999999, 'usuario_id' => $this->usuario(), 'assunto' => 'capacidade',
                'alteracoes' => '{}', 'chave_idempotencia' => 'k', 'created_at' => now(),
            ]),
        ] as $inserir) {
            try {
                $inserir();
            } catch (QueryException) {
                $recusou++;
            }
        }

        $this->assertSame(3, $recusou);
    }

    public function test_banco_recusa_usuario_que_nao_existe_no_historico(): void
    {
        $this->exigeTabelas();
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        $fazenda = $this->fazenda();

        $this->expectException(QueryException::class);
        DB::table('configuracao_fazenda_historico')->insert([
            'fazenda_id' => $fazenda, 'usuario_id' => 999999, 'assunto' => 'capacidade',
            'alteracoes' => '{}', 'chave_idempotencia' => 'k', 'created_at' => now(),
        ]);
    }
}
