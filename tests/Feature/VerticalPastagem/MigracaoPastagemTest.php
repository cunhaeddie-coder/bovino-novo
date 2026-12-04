<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\Fazenda;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DAp3, migração D (2026_12_04_300002_piquetes_e_movimentos): sobe, desce e
 * sobe com dados; a carga das trocas vira movimentos (os animais do lote na
 * data, pelo histórico, ou os de hoje); o lugar atual de cada animal é o
 * destino do último movimento; trocas_piquete fica intacta; dias_descanso
 * passa a aceitar vazio. Escrito antes da migração (PG06).
 *
 * O cenário (todas as datas de 2026), com os animais a1 a a8:
 *   - Lote 1, com histórico: criado em 01/10 com a1, a2 e a3; a3 retirado em
 *     10/10 (e vendido depois); a4 colocado em 20/10.
 *   - Lote 2, sem histórico nenhum: a5 e a6 (a6 vendido depois da troca).
 *   - Lote 3, com histórico só depois da troca (criado em 01/10): a7.
 *   - a8 nunca esteve numa troca.
 *   - Trocas, na ordem dos ids (a data de T4 vem depois da de T5 e a de T6
 *     antes de todas): T1 05/10 lote 1, sem origem para A; T2 15/10 lote 1,
 *     de A para B; T3 25/10 lote 1, de B para A (A saiu em 15/10, 10 dias, e
 *     o prazo de A é 30: gravada como interrompida); T4 01/12 lote 1, de A
 *     para B (B saiu em 25/10, 37 dias, prazo 10: cumprida); T5 10/11 lote 2,
 *     sem origem para C; T6 01/09 lote 3, sem origem para A.
 */
class MigracaoPastagemTest extends TestCase
{
    use RefreshDatabase;

    private const COLUNAS_PIQUETE = [
        'tamanho', 'tamanho_unidade', 'tamanho_hectares_por_unidade', 'tamanho_unidade_nome', 'tipo_pastagem_id',
        'capacidade_media', 'capacidade_aguas', 'capacidade_seca', 'dias_uso',
        'situacao_manual', 'situacao_manual_desde', 'observacao', 'arquivado_em',
    ];

    private const TABELAS = ['piquete_historico', 'movimentos_pastagem', 'movimento_pastagem_destinos', 'movimento_pastagem_animais'];

    private int $fazenda;

    private int $usuario;

    /** @var array<string,int> */
    private array $piquete = [];

    /** @var array<string,int> */
    private array $animal = [];

    /** @var array<string,int> */
    private array $troca = [];

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_300002_piquetes_e_movimentos.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Esperança', 'estado' => 'MT'])->id;
        $this->usuario = app(AuthService::class)->registrar('Ana Ribeiro', 'ana@boaesperanca.com', null, 'senha123')->id;
    }

    // ---------------------------------------------------------------- preparo

    private function lote(string $nome): int
    {
        return DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function animalNo(string $nome, ?int $lote, string $status = 'ativo'): void
    {
        $this->animal[$nome] = DB::table('animais')->insertGetId([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'custo_aquisicao' => 1000, 'status' => $status,
            'data_saida' => $status === 'vendido' ? '2026-11-20' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function historicoDoLote(int $lote, string $tipo, array $animais, string $quando, string $chave): void
    {
        DB::table('lote_historico')->insert([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'usuario_id' => $this->usuario, 'tipo' => $tipo,
            'animal_ids' => json_encode(array_map(fn (string $a) => $this->animal[$a], $animais)),
            'chave_idempotencia' => $chave, 'created_at' => $quando,
        ]);
    }

    private function piquetes(): void
    {
        foreach (['A' => 30, 'B' => 10, 'C' => 20] as $nome => $dias) {
            $this->piquete[$nome] = DB::table('piquetes')->insertGetId([
                'fazenda_id' => $this->fazenda, 'nome' => "Piquete {$nome}", 'dias_descanso' => $dias, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function trocaDe(string $nome, int $lote, ?string $origem, string $destino, string $data, bool $interrompida): void
    {
        $this->troca[$nome] = DB::table('trocas_piquete')->insertGetId([
            'fazenda_id' => $this->fazenda, 'lote_id' => $lote,
            'piquete_origem_id' => $origem === null ? null : $this->piquete[$origem], 'piquete_destino_id' => $this->piquete[$destino],
            'data_troca' => "{$data} 08:00:00", 'descanso_interrompido' => $interrompida,
            'chave_idempotencia' => "troca-{$nome}", 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** O banco como estava antes da D, com o cenário do cabeçalho gravado nas tabelas antigas. */
    private function bancoAntigoComOCenario(): void
    {
        $this->migracao()->down();

        $this->piquetes();
        $l1 = $this->lote('Lote 1');
        $l2 = $this->lote('Lote 2');
        $l3 = $this->lote('Lote 3');

        // Hoje: a1, a2 e a4 no lote 1 (a3 saiu em 10/10); a5 e a6 no lote 2; a7 no lote 3.
        $this->animalNo('a1', $l1);
        $this->animalNo('a2', $l1);
        $this->animalNo('a3', null, 'vendido');
        $this->animalNo('a4', $l1);
        $this->animalNo('a5', $l2);
        $this->animalNo('a6', $l2, 'vendido');
        $this->animalNo('a7', $l3);
        $this->animalNo('a8', null);

        $this->historicoDoLote($l1, 'criado', ['a1', 'a2', 'a3'], '2026-10-01 09:00:00', 'lh-1');
        $this->historicoDoLote($l1, 'retirados', ['a3'], '2026-10-10 09:00:00', 'lh-2');
        $this->historicoDoLote($l1, 'colocados', ['a4'], '2026-10-20 09:00:00', 'lh-3');
        $this->historicoDoLote($l3, 'criado', ['a7'], '2026-10-01 09:00:00', 'lh-4');

        $this->trocaDe('T1', $l1, null, 'A', '2026-10-05', false);
        $this->trocaDe('T2', $l1, 'A', 'B', '2026-10-15', false);
        $this->trocaDe('T3', $l1, 'B', 'A', '2026-10-25', true);
        $this->trocaDe('T4', $l1, 'A', 'B', '2026-12-01', false);
        $this->trocaDe('T5', $l2, null, 'C', '2026-11-10', false);
        $this->trocaDe('T6', $l3, null, 'A', '2026-09-01', false);

        $this->assertFalse(Schema::hasTable('movimentos_pastagem'));
        $this->assertFalse(Schema::hasColumn('animais', 'piquete_id'));
    }

    private function movimentoDa(string $troca): object
    {
        $movimento = DB::table('movimentos_pastagem')->where('troca_piquete_id', $this->troca[$troca])->first();
        $this->assertNotNull($movimento, "a troca {$troca} não virou movimento");

        return $movimento;
    }

    /** @return array<int,string> os nomes dos animais do movimento, em ordem. */
    private function animaisDo(object $movimento): array
    {
        $porId = array_flip($this->animal);

        return DB::table('movimento_pastagem_animais')->where('movimento_id', $movimento->id)->orderBy('animal_id')->pluck('animal_id')
            ->map(fn ($id) => $porId[$id])->all();
    }

    private function destinoDo(object $movimento): object
    {
        $destinos = DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimento->id)->get();
        $this->assertCount(1, $destinos, 'uma troca de lote inteiro tem um destino só');

        return $destinos[0];
    }

    private function indice(string $tabela, array $colunas): ?array
    {
        foreach (Schema::getIndexes($tabela) as $indice) {
            if ($indice['columns'] === $colunas) {
                return $indice;
            }
        }

        return null;
    }

    private function recusa(callable $acao, string $quando): void
    {
        try {
            $acao();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("o banco devia recusar: {$quando}");
    }

    // ---------------------------------------------------------------- estrutura

    public function test_sobe_com_as_colunas_novas_do_piquete_e_a_coluna_do_lugar_do_animal(): void
    {
        foreach (self::COLUNAS_PIQUETE as $coluna) {
            $this->assertTrue(Schema::hasColumn('piquetes', $coluna), "piquetes.{$coluna}");
        }
        $this->assertTrue(Schema::hasColumn('animais', 'piquete_id'));
        foreach (self::TABELAS as $tabela) {
            $this->assertTrue(Schema::hasTable($tabela), $tabela);
        }

        $this->assertNotNull($this->indice('piquetes', ['fazenda_id', 'arquivado_em']));
        $this->assertNotNull($this->indice('animais', ['fazenda_id', 'piquete_id']));
    }

    public function test_sobe_com_as_tabelas_do_movimento_e_as_unicidades(): void
    {
        foreach ([
            'movimentos_pastagem' => ['id', 'fazenda_id', 'usuario_id', 'data', 'lote_id', 'troca_piquete_id', 'carga', 'desfeito_em', 'desfeito_por', 'chave_idempotencia', 'created_at', 'updated_at'],
            'movimento_pastagem_destinos' => ['id', 'movimento_id', 'piquete_id', 'descanso', 'dias_vazio', 'prazo_descanso'],
            'movimento_pastagem_animais' => ['id', 'movimento_id', 'destino_id', 'animal_id', 'piquete_origem_id'],
            'piquete_historico' => ['id', 'fazenda_id', 'piquete_id', 'usuario_id', 'tipo', 'alteracoes', 'chave_idempotencia', 'created_at'],
        ] as $tabela => $colunas) {
            foreach ($colunas as $coluna) {
                $this->assertTrue(Schema::hasColumn($tabela, $coluna), "{$tabela}.{$coluna}");
            }
        }

        foreach ([
            ['movimentos_pastagem', ['troca_piquete_id']],
            ['movimentos_pastagem', ['fazenda_id', 'chave_idempotencia']],
            ['movimento_pastagem_destinos', ['movimento_id', 'piquete_id']],
            ['movimento_pastagem_animais', ['movimento_id', 'animal_id']],
            ['piquete_historico', ['fazenda_id', 'chave_idempotencia']],
        ] as [$tabela, $colunas]) {
            $indice = $this->indice($tabela, $colunas);
            $this->assertNotNull($indice, $tabela.' ('.implode(', ', $colunas).')');
            $this->assertTrue($indice['unique'], $tabela.' ('.implode(', ', $colunas).') é única');
        }

        $this->assertNotNull($this->indice('movimentos_pastagem', ['fazenda_id', 'data']));
        $this->assertNotNull($this->indice('movimento_pastagem_animais', ['animal_id', 'movimento_id']));
        $this->assertNotNull($this->indice('movimento_pastagem_animais', ['piquete_origem_id']));
        $this->assertNotNull($this->indice('piquete_historico', ['piquete_id', 'id']));
    }

    public function test_dias_descanso_aceita_vazio_depois_de_subir_e_depois_de_descer(): void
    {
        DB::table('piquetes')->insert(['fazenda_id' => $this->fazenda, 'nome' => 'Sem prazo', 'dias_descanso' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(DB::table('piquetes')->where('nome', 'Sem prazo')->value('dias_descanso'));

        $this->migracao()->down();
        DB::table('piquetes')->insert(['fazenda_id' => $this->fazenda, 'nome' => 'Sem prazo 2', 'dias_descanso' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(DB::table('piquetes')->where('nome', 'Sem prazo 2')->value('dias_descanso'), 'o down não inventa prazo e não volta a exigir');
        $this->assertNull(DB::table('piquetes')->where('nome', 'Sem prazo')->value('dias_descanso'));
    }

    public function test_piquete_novo_nasce_com_as_colunas_novas_vazias(): void
    {
        $id = DB::table('piquetes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Pasto do Fundo', 'created_at' => now(), 'updated_at' => now()]);

        $piquete = DB::table('piquetes')->where('id', $id)->first();
        foreach (self::COLUNAS_PIQUETE as $coluna) {
            $this->assertNull($piquete->{$coluna}, $coluna);
        }
    }

    public function test_banco_guarda_o_tamanho_com_a_unidade_do_dia_e_a_capacidade_inteira(): void
    {
        $id = DB::table('piquetes')->insertGetId([
            'fazenda_id' => $this->fazenda, 'nome' => 'Pasto da Sede', 'dias_descanso' => 25, 'tamanho' => 12.5,
            'tamanho_unidade' => 'alqueire_paulista', 'tamanho_hectares_por_unidade' => 2.42,
            'capacidade_aguas' => 40, 'capacidade_seca' => 22, 'dias_uso' => 7,
            'situacao_manual' => 'vedado', 'situacao_manual_desde' => '2026-11-03', 'observacao' => 'Cerca nova',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $piquete = DB::table('piquetes')->where('id', $id)->first();
        $this->assertEqualsWithDelta(12.5, (float) $piquete->tamanho, 0.001);
        $this->assertSame('alqueire_paulista', $piquete->tamanho_unidade);
        $this->assertEqualsWithDelta(2.42, (float) $piquete->tamanho_hectares_por_unidade, 0.0001);
        $this->assertSame(40, (int) $piquete->capacidade_aguas);
        $this->assertSame(22, (int) $piquete->capacidade_seca);
        $this->assertSame('vedado', $piquete->situacao_manual);
        $this->assertSame('2026-11-03', substr((string) $piquete->situacao_manual_desde, 0, 10));
    }

    public function test_banco_recusa_o_que_a_dap3_manda_unico(): void
    {
        $this->assertTrue(Schema::hasTable('movimentos_pastagem'));
        $this->piquetes();
        $l = $this->lote('Lote X');
        $this->animalNo('x1', $l);
        $this->animalNo('x2', $l);
        $movimento = fn (?int $troca, string $chave) => DB::table('movimentos_pastagem')->insertGetId([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->usuario, 'data' => '2026-12-04', 'lote_id' => $l,
            'troca_piquete_id' => $troca, 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Chave repetida na mesma fazenda; sem troca, vários movimentos podem existir.
        $m1 = $movimento(null, 'k1');
        $movimento(null, 'k2');
        $outraFazenda = Fazenda::create(['nome' => 'Sítio Rio Claro', 'estado' => 'MT'])->id;
        DB::table('movimentos_pastagem')->insert([
            'fazenda_id' => $outraFazenda, 'usuario_id' => $this->usuario, 'data' => '2026-12-04',
            'chave_idempotencia' => 'k1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->recusa(fn () => $movimento(null, 'k1'), 'mesma chave na mesma fazenda');

        // Um destino por piquete e um animal por movimento.
        $destino = DB::table('movimento_pastagem_destinos')->insertGetId(['movimento_id' => $m1, 'piquete_id' => $this->piquete['A'], 'descanso' => 'primeira_entrada']);
        $this->recusa(fn () => DB::table('movimento_pastagem_destinos')->insert(['movimento_id' => $m1, 'piquete_id' => $this->piquete['A'], 'descanso' => 'cumprido']), 'o mesmo piquete duas vezes no movimento');
        DB::table('movimento_pastagem_animais')->insert(['movimento_id' => $m1, 'destino_id' => $destino, 'animal_id' => $this->animal['x1']]);
        $this->recusa(fn () => DB::table('movimento_pastagem_animais')->insert(['movimento_id' => $m1, 'destino_id' => $destino, 'animal_id' => $this->animal['x1']]), 'o mesmo animal duas vezes no movimento');
        DB::table('movimento_pastagem_animais')->insert(['movimento_id' => $m1, 'destino_id' => $destino, 'animal_id' => $this->animal['x2'], 'piquete_origem_id' => $this->piquete['B']]);

        // Uma troca vira um movimento só.
        $troca = DB::table('trocas_piquete')->insertGetId([
            'fazenda_id' => $this->fazenda, 'lote_id' => $l, 'piquete_destino_id' => $this->piquete['C'], 'data_troca' => '2026-12-01 08:00:00',
            'descanso_interrompido' => false, 'chave_idempotencia' => 'tr', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $movimento($troca, 'k3');
        $this->recusa(fn () => $movimento($troca, 'k4'), 'a mesma troca em dois movimentos');
    }

    public function test_banco_recusa_chave_estrangeira_que_nao_existe(): void
    {
        $this->assertTrue(Schema::hasTable('movimentos_pastagem'));
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $this->recusa(fn () => DB::table('movimentos_pastagem')->insert(['fazenda_id' => 999999, 'data' => '2026-12-04', 'chave_idempotencia' => 'f1', 'created_at' => now(), 'updated_at' => now()]), 'movimento de fazenda que não existe');
        $this->recusa(fn () => DB::table('movimento_pastagem_destinos')->insert(['movimento_id' => 999999, 'piquete_id' => 999999, 'descanso' => 'sem_prazo']), 'destino de movimento que não existe');
        $this->recusa(fn () => DB::table('piquete_historico')->insert(['fazenda_id' => $this->fazenda, 'usuario_id' => 999999, 'tipo' => 'cadastrado', 'alteracoes' => '{}', 'chave_idempotencia' => 'f2', 'created_at' => now()]), 'histórico de usuário que não existe');
        $this->recusa(fn () => DB::table('animais')->insert(['fazenda_id' => $this->fazenda, 'status' => 'ativo', 'piquete_id' => 999999, 'created_at' => now(), 'updated_at' => now()]), 'animal em piquete que não existe');
    }

    public function test_o_historico_do_piquete_excluido_fica_com_o_piquete_anulado(): void
    {
        $this->assertTrue(Schema::hasTable('piquete_historico'));
        $piquete = DB::table('piquetes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Pasto Velho', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('piquete_historico')->insert([
            'fazenda_id' => $this->fazenda, 'piquete_id' => $piquete, 'usuario_id' => $this->usuario, 'tipo' => 'excluido',
            'alteracoes' => json_encode(['nome' => 'Pasto Velho']), 'chave_idempotencia' => 'h1', 'created_at' => now(),
        ]);
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        DB::table('piquetes')->where('id', $piquete)->delete();

        $linha = DB::table('piquete_historico')->where('chave_idempotencia', 'h1')->first();
        $this->assertNotNull($linha, 'a linha do excluído fica');
        $this->assertNull($linha->piquete_id, 'nullOnDelete: o nome fica nos dados');
        $this->assertSame('Pasto Velho', json_decode($linha->alteracoes, true)['nome']);
    }

    // ---------------------------------------------------------------- a carga

    public function test_cada_troca_vira_um_movimento_com_data_lote_chave_e_sem_pessoa(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        $this->assertSame(6, DB::table('movimentos_pastagem')->count());
        $esperado = [
            'T1' => ['2026-10-05', 'Lote 1'], 'T2' => ['2026-10-15', 'Lote 1'], 'T3' => ['2026-10-25', 'Lote 1'],
            'T4' => ['2026-12-01', 'Lote 1'], 'T5' => ['2026-11-10', 'Lote 2'], 'T6' => ['2026-09-01', 'Lote 3'],
        ];
        foreach ($esperado as $troca => [$data, $lote]) {
            $m = $this->movimentoDa($troca);
            $this->assertSame($data, substr((string) $m->data, 0, 10), "data de {$troca}");
            $this->assertSame($lote, DB::table('lotes')->where('id', $m->lote_id)->value('nome'), "lote de {$troca}");
            $this->assertSame('troca:'.$this->troca[$troca], $m->chave_idempotencia);
            $this->assertSame($this->fazenda, (int) $m->fazenda_id);
            $this->assertNull($m->usuario_id, 'a carga fica sem pessoa: autor não registrado');
            $this->assertNull($m->desfeito_em);
            $this->assertNull($m->desfeito_por);
        }
    }

    public function test_o_destino_e_a_origem_de_cada_movimento_vem_da_troca(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        foreach (['T1' => 'A', 'T2' => 'B', 'T3' => 'A', 'T4' => 'B', 'T5' => 'C', 'T6' => 'A'] as $troca => $destino) {
            $this->assertSame($this->piquete[$destino], (int) $this->destinoDo($this->movimentoDa($troca))->piquete_id, "destino de {$troca}");
        }
        $origem = fn (string $troca) => DB::table('movimento_pastagem_animais')->where('movimento_id', $this->movimentoDa($troca)->id)->pluck('piquete_origem_id')->unique()->values()->all();
        $this->assertSame([null], $origem('T1'));
        $this->assertSame([$this->piquete['A']], array_map('intval', $origem('T2')));
        $this->assertSame([$this->piquete['B']], array_map('intval', $origem('T3')));
        $this->assertSame([$this->piquete['A']], array_map('intval', $origem('T4')));
        $this->assertSame([null], $origem('T5'));
    }

    public function test_o_descanso_carregado_e_interrompido_cumprido_ou_primeira_entrada(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        $this->assertSame('primeira_entrada', $this->destinoDo($this->movimentoDa('T1'))->descanso, 'A nunca teve saída antes de 05/10');
        $this->assertSame('primeira_entrada', $this->destinoDo($this->movimentoDa('T2'))->descanso, 'B nunca teve saída antes de 15/10');
        $this->assertSame('interrompido', $this->destinoDo($this->movimentoDa('T3'))->descanso, 'a troca gravou verdadeiro');
        $this->assertSame('cumprido', $this->destinoDo($this->movimentoDa('T4'))->descanso, 'B saiu em 25/10 e a troca gravou falso');
        $this->assertSame('primeira_entrada', $this->destinoDo($this->movimentoDa('T5'))->descanso);
        $this->assertSame('primeira_entrada', $this->destinoDo($this->movimentoDa('T6'))->descanso);
    }

    public function test_troca_com_historico_do_lote_leva_os_animais_daquele_dia_inclusive_o_que_saiu_depois(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        $t1 = $this->movimentoDa('T1');
        $this->assertSame('pelo_historico', $t1->carga);
        $this->assertSame(['a1', 'a2', 'a3'], $this->animaisDo($t1), 'a3 estava no lote em 05/10 e saiu em 10/10');

        $t2 = $this->movimentoDa('T2');
        $this->assertSame('pelo_historico', $t2->carga);
        $this->assertSame(['a1', 'a2'], $this->animaisDo($t2), 'a3 já tinha saído; a4 ainda não tinha entrado');

        $t3 = $this->movimentoDa('T3');
        $this->assertSame('pelo_historico', $t3->carga);
        $this->assertSame(['a1', 'a2', 'a4'], $this->animaisDo($t3), 'a4 entrou em 20/10');
        $this->assertSame(['a1', 'a2', 'a4'], $this->animaisDo($this->movimentoDa('T4')));
    }

    public function test_troca_sem_historico_leva_os_do_lote_de_hoje_marcados_pelo_lote_atual(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        $t5 = $this->movimentoDa('T5');
        $this->assertSame('pelo_lote_atual', $t5->carga, 'o lote 2 não tem histórico nenhum');
        $this->assertSame(['a5', 'a6'], $this->animaisDo($t5), 'inclui o a6, que saiu da fazenda depois');

        $t6 = $this->movimentoDa('T6');
        $this->assertSame('pelo_lote_atual', $t6->carga, 'o histórico do lote 3 só começa em 01/10, depois da troca de 01/09');
        $this->assertSame(['a7'], $this->animaisDo($t6));
    }

    public function test_o_lugar_atual_do_animal_e_o_destino_do_ultimo_movimento_dele(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        $lugar = fn (string $animal) => DB::table('animais')->where('id', $this->animal[$animal])->value('piquete_id');
        $this->assertSame($this->piquete['B'], (int) $lugar('a1'), 'T1 A, T2 B, T3 A, T4 B');
        $this->assertSame($this->piquete['B'], (int) $lugar('a2'));
        $this->assertSame($this->piquete['A'], (int) $lugar('a3'), 'o vendido fica onde a última troca dele o pôs');
        $this->assertSame($this->piquete['B'], (int) $lugar('a4'), 'T3 A, T4 B');
        $this->assertSame($this->piquete['C'], (int) $lugar('a5'));
        $this->assertSame($this->piquete['C'], (int) $lugar('a6'));
        $this->assertSame($this->piquete['A'], (int) $lugar('a7'), 'a troca de 01/09 é a única dele');
        $this->assertNull($lugar('a8'), 'quem nunca esteve numa troca fica sem piquete');
    }

    public function test_o_animal_que_saiu_da_fazenda_antes_do_dia_da_troca_fica_fora_pelo_historico(): void
    {
        $this->bancoAntigoComOCenario();
        $lote1 = (int) DB::table('lotes')->where('nome', 'Lote 1')->value('id');
        // Colocados em 02/10, antes da primeira troca do lote, e vendidos em dias diferentes.
        $this->animalNo('a9', null, 'vendido');
        $this->animalNo('a10', null, 'vendido');
        $this->animalNo('a11', null, 'vendido');
        foreach (['a9' => '2026-10-03', 'a10' => '2026-10-20', 'a11' => '2026-10-05'] as $nome => $saida) {
            DB::table('animais')->where('id', $this->animal[$nome])->update(['data_saida' => $saida]);
        }
        $this->historicoDoLote($lote1, 'colocados', ['a9', 'a10', 'a11'], '2026-10-02 09:00:00', 'lh-9');

        $this->migracao()->up();

        $t1 = $this->movimentoDa('T1');
        $this->assertSame('pelo_historico', $t1->carga);
        $this->assertSame(['a1', 'a2', 'a3', 'a10', 'a11'], $this->animaisDo($t1), 'a9 saiu em 03/10, antes da troca de 05/10; a11 saiu no mesmo dia e entra');
        $this->assertSame(['a1', 'a2', 'a10'], $this->animaisDo($this->movimentoDa('T2')), 'a11 saiu em 05/10, antes de 15/10');
        $this->assertSame(['a1', 'a2', 'a4'], $this->animaisDo($this->movimentoDa('T3')), 'a10 saiu em 20/10, antes de 25/10');
        $this->assertNull(DB::table('animais')->where('id', $this->animal['a9'])->value('piquete_id'), 'quem ficou fora de toda troca não ganha lugar');
        $this->assertSame($this->piquete['A'], (int) DB::table('animais')->where('id', $this->animal['a11'])->value('piquete_id'), 'a11 só esteve na T1, que foi para A');
        $this->assertSame($this->piquete['B'], (int) DB::table('animais')->where('id', $this->animal['a10'])->value('piquete_id'), 'a10 esteve na T1 e na T2, que foi para B');
    }

    public function test_o_animal_que_saiu_da_fazenda_antes_do_dia_da_troca_fica_fora_pelo_lote_atual(): void
    {
        $this->bancoAntigoComOCenario();
        $lote2 = (int) DB::table('lotes')->where('nome', 'Lote 2')->value('id');
        $this->animalNo('a12', $lote2, 'vendido');
        $this->animalNo('a13', $lote2, 'vendido');
        DB::table('animais')->where('id', $this->animal['a12'])->update(['data_saida' => '2026-11-05']);
        DB::table('animais')->where('id', $this->animal['a13'])->update(['data_saida' => '2026-11-10']);

        $this->migracao()->up();

        $t5 = $this->movimentoDa('T5');
        $this->assertSame('pelo_lote_atual', $t5->carga);
        $this->assertSame(['a5', 'a6', 'a13'], $this->animaisDo($t5), 'a12 saiu em 05/11, antes de 10/11; a13 saiu no mesmo dia e entra');
        $this->assertNull(DB::table('animais')->where('id', $this->animal['a12'])->value('piquete_id'));
        $this->assertSame($this->piquete['C'], (int) DB::table('animais')->where('id', $this->animal['a13'])->value('piquete_id'));
    }

    public function test_o_destino_carregado_fica_com_dias_vazio_e_prazo_descanso_nulos(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        foreach (['T1', 'T2', 'T3', 'T4', 'T5', 'T6'] as $troca) {
            $destino = $this->destinoDo($this->movimentoDa($troca));
            $this->assertNull($destino->dias_vazio, "{$troca}: a troca não gravou o que conferiu");
            $this->assertNull($destino->prazo_descanso, "{$troca}: a troca não gravou o que conferiu");
        }
    }

    public function test_subir_de_novo_depois_de_uma_troca_nova_leva_so_ela_sem_duplicar_as_ja_carregadas(): void
    {
        $this->bancoAntigoComOCenario();
        $this->migracao()->up();
        $idsAntes = DB::table('movimentos_pastagem')->orderBy('id')->pluck('id')->all();
        $linhasAntes = DB::table('movimento_pastagem_animais')->count();
        // Depois da carga, um animal do outro lote mudou de lugar: a subida seguinte não pode desfazer isso.
        DB::table('animais')->where('id', $this->animal['a5'])->update(['piquete_id' => $this->piquete['B']]);
        $lote1 = (int) DB::table('lotes')->where('nome', 'Lote 1')->value('id');
        $this->trocaDe('T7', $lote1, 'B', 'A', '2026-12-05', false);

        $this->migracao()->up();

        $this->assertSame(7, DB::table('movimentos_pastagem')->count());
        $this->assertSame($idsAntes, DB::table('movimentos_pastagem')->orderBy('id')->limit(6)->pluck('id')->all(), 'as seis primeiras não se refazem');
        $t7 = $this->movimentoDa('T7');
        $this->assertSame('troca:'.$this->troca['T7'], $t7->chave_idempotencia);
        $this->assertSame(['a1', 'a2', 'a4'], $this->animaisDo($t7));
        $this->assertSame('cumprido', $this->destinoDo($t7)->descanso, 'A saiu na T4, e a T7 não foi gravada como interrompida');
        $this->assertSame($linhasAntes + 3, DB::table('movimento_pastagem_animais')->count());
        $lugar = fn (string $animal) => (int) DB::table('animais')->where('id', $this->animal[$animal])->value('piquete_id');
        $this->assertSame($this->piquete['A'], $lugar('a1'), 'o lugar vai para os animais da troca nova');
        $this->assertSame($this->piquete['A'], $lugar('a4'));
        $this->assertSame($this->piquete['B'], $lugar('a5'), 'quem não está na troca nova fica onde estava');
    }

    public function test_a_ordem_da_carga_e_por_data_e_id_e_nao_so_pelo_id(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();

        // T4 (id 4) tem data depois de T5 (id 5), e T6 (id 6) é a mais antiga: os movimentos nascem na ordem da data.
        $porData = DB::table('movimentos_pastagem')->orderBy('id')->pluck('troca_piquete_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame(
            [$this->troca['T6'], $this->troca['T1'], $this->troca['T2'], $this->troca['T3'], $this->troca['T5'], $this->troca['T4']],
            $porData
        );
    }

    public function test_trocas_piquete_e_os_piquetes_ficam_intactos(): void
    {
        $this->bancoAntigoComOCenario();
        $antes = DB::table('trocas_piquete')->orderBy('id')->get()->map(fn ($l) => (array) $l)->all();
        $piquetesAntes = DB::table('piquetes')->orderBy('id')->get(['id', 'fazenda_id', 'nome', 'dias_descanso'])->map(fn ($l) => (array) $l)->all();

        $this->migracao()->up();

        $this->assertSame($antes, DB::table('trocas_piquete')->orderBy('id')->get()->map(fn ($l) => (array) $l)->all(), 'Regra Zero: nada se apaga nem se muda');
        $this->assertSame($piquetesAntes, DB::table('piquetes')->orderBy('id')->get(['id', 'fazenda_id', 'nome', 'dias_descanso'])->map(fn ($l) => (array) $l)->all());
        $this->assertSame(8, DB::table('animais')->count());
    }

    public function test_sem_nenhuma_troca_sobe_sem_movimento_e_sem_lugar(): void
    {
        $this->migracao()->down();
        $lote = $this->lote('Lote Vazio');
        $this->animalNo('v1', $lote);

        $this->migracao()->up();

        $this->assertSame(0, DB::table('movimentos_pastagem')->count());
        $this->assertSame(0, DB::table('movimento_pastagem_animais')->count());
        $this->assertNull(DB::table('animais')->where('id', $this->animal['v1'])->value('piquete_id'));
    }

    // ---------------------------------------------------------------- descer e subir com dados

    public function test_desce_com_dados_leva_as_tabelas_novas_e_nao_mexe_no_que_existia(): void
    {
        $this->bancoAntigoComOCenario();
        $this->migracao()->up();
        $this->assertSame(6, DB::table('movimentos_pastagem')->count());

        $this->migracao()->down();

        foreach (self::TABELAS as $tabela) {
            $this->assertFalse(Schema::hasTable($tabela), "{$tabela} sai ao descer: a carga se desfaz junto");
        }
        foreach (self::COLUNAS_PIQUETE as $coluna) {
            $this->assertFalse(Schema::hasColumn('piquetes', $coluna), "piquetes.{$coluna}");
        }
        $this->assertFalse(Schema::hasColumn('animais', 'piquete_id'));
        $this->assertSame(6, DB::table('trocas_piquete')->count(), 'trocas_piquete intacta');
        $this->assertSame(3, DB::table('piquetes')->count());
        $this->assertSame(8, DB::table('animais')->count());
        $this->assertSame(4, DB::table('lote_historico')->count());
        $this->assertSame(30, (int) DB::table('piquetes')->where('id', $this->piquete['A'])->value('dias_descanso'));
    }

    public function test_sobe_de_novo_depois_de_descer_com_a_mesma_carga(): void
    {
        $this->bancoAntigoComOCenario();
        $this->migracao()->up();
        $this->migracao()->down();

        $this->migracao()->up();

        $this->assertSame(6, DB::table('movimentos_pastagem')->count());
        $this->assertSame(
            ['pelo_historico', 'pelo_historico', 'pelo_historico', 'pelo_historico', 'pelo_lote_atual', 'pelo_lote_atual'],
            collect(['T1', 'T2', 'T3', 'T4', 'T5', 'T6'])->map(fn ($t) => $this->movimentoDa($t)->carga)->all()
        );
        $this->assertSame(['a1', 'a2', 'a4'], $this->animaisDo($this->movimentoDa('T4')));
        $this->assertSame($this->piquete['B'], (int) DB::table('animais')->where('id', $this->animal['a1'])->value('piquete_id'));
        $this->assertSame('interrompido', $this->destinoDo($this->movimentoDa('T3'))->descanso);

        $this->migracao()->down();
        $this->assertSame(6, DB::table('trocas_piquete')->count());
    }

    public function test_sobe_duas_vezes_sem_erro_e_sem_duplicar_a_carga(): void
    {
        $this->bancoAntigoComOCenario();

        $this->migracao()->up();
        $this->migracao()->up();

        $this->assertSame(6, DB::table('movimentos_pastagem')->count());
        $this->assertSame(6, DB::table('movimento_pastagem_destinos')->count());
        $this->assertSame(['a1', 'a2', 'a3'], $this->animaisDo($this->movimentoDa('T1')));
    }

    // ------------------------------------------- a subida pela metade (DAp15, MT)

    /** Cria à mão o movimentos_pastagem sem as chaves e sem a única, e o piquete_id sem a chave. */
    private function bancoPelaMetade(): void
    {
        $this->migracao()->down();

        Schema::table('animais', fn ($table) => $table->unsignedBigInteger('piquete_id')->nullable());
        Schema::create('movimentos_pastagem', function ($table) {
            $table->id();
            $table->unsignedBigInteger('fazenda_id');
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->date('data');
            $table->unsignedBigInteger('lote_id')->nullable();
            $table->unsignedBigInteger('troca_piquete_id')->nullable();
            $table->string('carga', 20)->nullable();
            $table->timestamp('desfeito_em')->nullable();
            $table->unsignedBigInteger('desfeito_por')->nullable();
            $table->string('chave_idempotencia');
            $table->timestamps();
        });
    }

    private function temChave(string $tabela, array $colunas): bool
    {
        foreach (Schema::getForeignKeys($tabela) as $chave) {
            if ($chave['columns'] === $colunas) {
                return true;
            }
        }

        return false;
    }

    public function test_sobe_de_novo_sobre_a_tabela_vazia_pela_metade_e_devolve_as_chaves_e_a_unica(): void
    {
        $this->bancoPelaMetade();
        $this->assertFalse($this->temChave('animais', ['piquete_id']));
        $this->assertFalse($this->temChave('movimentos_pastagem', ['fazenda_id']));

        $this->migracao()->up();

        $this->assertTrue($this->temChave('animais', ['piquete_id']));
        foreach (['fazenda_id', 'usuario_id', 'lote_id', 'troca_piquete_id', 'desfeito_por'] as $coluna) {
            $this->assertTrue($this->temChave('movimentos_pastagem', [$coluna]), "falta a chave de {$coluna}");
        }
        $unica = $this->indice('movimentos_pastagem', ['fazenda_id', 'chave_idempotencia']);
        $this->assertNotNull($unica);
        $this->assertTrue($unica['unique']);
        $this->assertTrue($this->indice('movimentos_pastagem', ['troca_piquete_id'])['unique']);
        foreach (self::TABELAS as $tabela) {
            $this->assertTrue(Schema::hasTable($tabela));
        }

        // e continua reversível
        $this->migracao()->down();
        $this->assertFalse(Schema::hasTable('movimentos_pastagem'));
        $this->assertFalse(Schema::hasColumn('animais', 'piquete_id'));
    }

    public function test_a_tabela_pela_metade_com_linha_para_a_subida_com_a_frase_e_nao_apaga_nada(): void
    {
        $this->bancoPelaMetade();
        DB::table('movimentos_pastagem')->insert([
            'fazenda_id' => $this->fazenda, 'data' => '2026-10-01', 'chave_idempotencia' => 'meio',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->migracao()->up();
            $this->fail('a subida devia parar');
        } catch (\RuntimeException $e) {
            $this->assertSame('A migração D ficou pela metade com dados: confira à mão.', $e->getMessage());
        }

        $this->assertSame(1, DB::table('movimentos_pastagem')->count());
        $this->assertFalse($this->temChave('movimentos_pastagem', ['fazenda_id']));
    }
}
