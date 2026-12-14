<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (E4-A2.05, DE14): as quatro migrações do pacote sobem, descem e sobem,
 * preenchem as linhas que já existem do jeito da DE14, não perdem dado das tabelas antigas, e o
 * down() que não cabe PARA com uma frase e não apaga nada. Molde: `VerticalDesfazer/MigracaoDesfazerTest`.
 */
class MigracaoRebanhoEtapa4Test extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVOS = [
        'identificacao' => '2026_12_16_100001_identificacao_e_valor_estimado.php',
        'saidas' => '2026_12_16_100002_saidas_e_volta.php',
        'desmamas' => '2026_12_16_100003_desmamas_e_reclassificacao_com_data.php',
        'trocas' => '2026_12_16_100004_trocas_transferencia_e_nascimento.php',
    ];

    private ?Usuario $usuario = null;

    private function migracao(string $nome): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVOS[$nome];
    }

    private function fazenda(string $nome = 'Fazenda Boa Vista', string $estado = 'MT'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => $estado]);
    }

    private function usuario(): Usuario
    {
        return $this->usuario ??= app(AuthService::class)->registrar('Marta', 'marta@fazenda.com', null, 'senha123');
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

    private function animal(Fazenda $fazenda, string $status = 'ativo', array $extra = []): int
    {
        return DB::table('animais')->insertGetId($extra + [
            'fazenda_id' => $fazenda->id, 'status' => $status, 'custo_aquisicao' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function morte(Fazenda $fazenda, array $animalIds, string $chave, array $extra = []): int
    {
        return DB::table('mortes')->insertGetId($extra + [
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode($animalIds), 'causa' => 'doenca',
            'data_morte' => '2026-12-01 10:00:00', 'chave_idempotencia' => $chave,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Desce as quatro, na ordem inversa, para gravar dado como era antes do pacote. */
    private function descerTodas(): void
    {
        foreach (['trocas', 'desmamas', 'saidas', 'identificacao'] as $nome) {
            $this->migracao($nome)->down();
        }
    }

    private function subirTodas(): void
    {
        foreach (['identificacao', 'saidas', 'desmamas', 'trocas'] as $nome) {
            $this->migracao($nome)->up();
        }
    }

    private function recusaDescer(string $nome, string $trecho): void
    {
        try {
            $this->migracao($nome)->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }

    public function test_sobe_com_tabelas_colunas_e_indices(): void
    {
        $this->assertTrue(Schema::hasColumns('animais', ['identificacao', 'identificacao_ativa', 'custo_e_estimativa']));
        $unico = $this->indice('animais', 'animais_fazenda_identificacao_ativa_unique');
        $this->assertNotNull($unico);
        $this->assertTrue($unico['unique']);
        $this->assertSame(['fazenda_id', 'identificacao_ativa'], $unico['columns']);
        $this->assertTrue(Schema::hasColumns('configuracoes_fazenda', ['valor_desmama_macho', 'valor_desmama_femea']));

        $this->assertTrue(Schema::hasColumns('mortes', ['tipo', 'observacao']));
        foreach (['id', 'fazenda_id', 'animal_id', 'morte_id', 'dia', 'usuario_id', 'chave_idempotencia'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('voltas_ao_rebanho', $coluna), $coluna);
        }
        $chave = $this->indice('voltas_ao_rebanho', 'voltas_ao_rebanho_fazenda_chave_unique');
        $this->assertNotNull($chave);
        $this->assertTrue($chave['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $chave['columns']);

        foreach (['id', 'fazenda_id', 'dia', 'animal_ids', 'valores', 'usuario_id', 'chave_idempotencia'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('desmamas', $coluna), $coluna);
        }
        $this->assertTrue($this->indice('desmamas', 'desmamas_fazenda_id_chave_idempotencia_unique')['unique']);
        $this->assertTrue(Schema::hasColumns('reclassificacoes_categoria', ['data', 'antes']));
        $this->assertTrue(Schema::hasColumns('reclassificacoes_finalidade', ['data', 'antes']));

        foreach (['id', 'fazenda_id', 'contraparte', 'fornecedor_id', 'dia', 'valor_combinado', 'saem', 'entram', 'usuario_id', 'chave_idempotencia'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('trocas_animais', $coluna), $coluna);
        }
        $this->assertTrue($this->indice('trocas_animais', 'trocas_animais_fazenda_id_chave_idempotencia_unique')['unique']);
        $this->assertTrue(Schema::hasColumn('transferencias_fazenda', 'data'));
        $this->assertTrue(Schema::hasColumns('nascimentos', ['mae_id', 'mortos', 'modo']));
        $this->assertFalse(Schema::hasColumn('nascimentos', 'nasceu_morto'));
        $this->assertTrue(Schema::hasColumn('transferencia_animal', 'lote_id'));
    }

    public function test_o_banco_recusa_a_identificacao_repetida_entre_ativos_e_a_libera_quando_o_animal_sai(): void
    {
        $fazenda = $this->fazenda();
        $outra = $this->fazenda('Outra');

        $primeiro = $this->animal($fazenda, 'ativo', ['identificacao' => '0042']);
        $this->animal($fazenda, 'ativo');                               // sem identificação: nula repete
        $this->animal($fazenda, 'ativo');
        $this->animal($outra, 'ativo', ['identificacao' => '0042']);     // outra fazenda cabe
        $this->assertSame('0042', DB::table('animais')->where('id', $primeiro)->value('identificacao_ativa'));

        try {
            $this->animal($fazenda, 'ativo', ['identificacao' => '0042']);
            $this->fail('a identificação não se repete entre os ativos');
        } catch (QueryException) {
        }

        // Quem saiu libera a identificação: a coluna gerada fica nula e a linha deixa de colidir.
        DB::table('animais')->where('id', $primeiro)->update(['status' => 'vendido']);
        $this->assertNull(DB::table('animais')->where('id', $primeiro)->value('identificacao_ativa'));
        $this->assertSame('0042', DB::table('animais')->where('id', $primeiro)->value('identificacao'));
        $this->animal($fazenda, 'ativo', ['identificacao' => '0042']);
        $this->animal($fazenda, 'morto', ['identificacao' => '0042']);   // saídos repetem entre si

        // Voltar a ativo com a identificação tomada é recusado.
        $this->expectException(QueryException::class);
        DB::table('animais')->where('id', $primeiro)->update(['status' => 'ativo']);
    }

    public function test_linhas_novas_nascem_com_os_padroes(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda);
        $morte = $this->morte($fazenda, [$animal], 'm-1');

        $this->assertSame(0, (int) DB::table('animais')->where('id', $animal)->value('custo_e_estimativa'));
        $this->assertSame('morte', DB::table('mortes')->where('id', $morte)->value('tipo'));
        $this->assertNull(DB::table('mortes')->where('id', $morte)->value('observacao'));
    }

    public function test_desce_sobe_e_desce_de_novo_preenchendo_as_linhas_que_ja_existiam_sem_perder_nada(): void
    {
        // Fazendas em fusos diferentes: a transferência usa o da ORIGEM; a mudança, o da própria fazenda.
        $origem = $this->fazenda('Origem', 'MT');           // America/Cuiaba (UTC-4)
        $destino = $this->fazenda('Destino', 'SP');         // America/Sao_Paulo (UTC-3)
        $this->assertNotSame($origem->fresh()->fuso, $destino->fresh()->fuso);

        $this->descerTodas();
        foreach (['identificacao', 'identificacao_ativa', 'custo_e_estimativa'] as $coluna) {
            $this->assertFalse(Schema::hasColumn('animais', $coluna), $coluna);
        }
        $this->assertFalse(Schema::hasColumn('configuracoes_fazenda', 'valor_desmama_macho'));
        $this->assertFalse(Schema::hasColumn('mortes', 'tipo'));
        $this->assertFalse(Schema::hasTable('voltas_ao_rebanho'));
        $this->assertFalse(Schema::hasTable('desmamas'));
        $this->assertFalse(Schema::hasColumn('reclassificacoes_categoria', 'data'));
        $this->assertFalse(Schema::hasColumn('reclassificacoes_finalidade', 'antes'));
        $this->assertFalse(Schema::hasTable('trocas_animais'));
        $this->assertFalse(Schema::hasColumn('transferencias_fazenda', 'data'));
        $this->assertFalse(Schema::hasColumn('nascimentos', 'mae_id'));
        $this->assertFalse(Schema::hasColumn('transferencia_animal', 'lote_id'));
        $this->assertNull($this->indice('animais', 'animais_fazenda_identificacao_ativa_unique'));

        // Dado como era antes do pacote.
        $mae = $this->animal($origem);
        $filho = $this->animal($origem);
        $morta = $this->animal($origem, 'morto');
        $morte = $this->morte($origem, [$morta], 'm-1');
        DB::table('configuracoes_fazenda')->insert(['fazenda_id' => $origem->id, 'unidade_area' => 'hectare', 'created_at' => now(), 'updated_at' => now()]);
        $nascimento = DB::table('nascimentos')->insertGetId([
            'fazenda_id' => $origem->id, 'animal_ids' => json_encode([$filho]), 'data_nascimento' => '2026-11-10 08:00:00',
            'chave_idempotencia' => 'n-1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // 02:00 UTC de 05/12 = 22:00 de 04/12 em Cuiabá (UTC-4) e em São Paulo (UTC-3): o dia é o do fuso.
        $categoria = DB::table('reclassificacoes_categoria')->insertGetId([
            'fazenda_id' => $origem->id, 'animal_ids' => json_encode([$mae]), 'categoria_nova' => 'vaca',
            'chave_idempotencia' => 'rc-1', 'created_at' => '2026-12-05 02:00:00', 'updated_at' => '2026-12-05 02:00:00',
        ]);
        $finalidade = DB::table('reclassificacoes_finalidade')->insertGetId([
            'fazenda_id' => $destino->id, 'animal_ids' => json_encode([$mae]), 'finalidade_nova' => 'cria',
            'chave_idempotencia' => 'rf-1', 'created_at' => '2026-12-05 12:00:00', 'updated_at' => '2026-12-05 12:00:00',
        ]);
        $transferencia = DB::table('transferencias_fazenda')->insertGetId([
            'fazenda_origem_id' => $origem->id, 'fazenda_destino_id' => $destino->id, 'chave_idempotencia' => 't-1',
            'data_transferencia' => '2026-12-06 01:30:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->subirTodas();

        $this->assertSame('morte', DB::table('mortes')->where('id', $morte)->value('tipo'));
        $this->assertNull(DB::table('mortes')->where('id', $morte)->value('observacao'));
        $this->assertNull(DB::table('configuracoes_fazenda')->where('fazenda_id', $origem->id)->value('valor_desmama_macho'));
        $this->assertNull(DB::table('animais')->where('id', $mae)->value('identificacao'));
        $this->assertSame(0, (int) DB::table('animais')->where('id', $mae)->value('custo_e_estimativa'));
        $this->assertSame('2026-12-04', substr((string) DB::table('reclassificacoes_categoria')->where('id', $categoria)->value('data'), 0, 10));
        $this->assertNull(DB::table('reclassificacoes_categoria')->where('id', $categoria)->value('antes'));
        $this->assertSame('2026-12-05', substr((string) DB::table('reclassificacoes_finalidade')->where('id', $finalidade)->value('data'), 0, 10));
        // 01:30 UTC de 06/12 = 21:30 de 05/12 em Cuiabá, o horário da origem.
        $this->assertSame('2026-12-05', substr((string) DB::table('transferencias_fazenda')->where('id', $transferencia)->value('data'), 0, 10));
        $linhaNascimento = DB::table('nascimentos')->where('id', $nascimento)->first();
        $this->assertNull($linhaNascimento->mae_id);
        $this->assertSame(0, (int) $linhaNascimento->mortos);
        $this->assertNull($linhaNascimento->modo);
        $this->assertSame([$filho], json_decode((string) $linhaNascimento->animal_ids, true));

        // O pacote em uso (LC2.35): com a identificação '0007' a descida PARA e não apaga o brinco; sem ela
        // (o controle), desce, e a descida de novo não perde o que existia antes da subida.
        DB::table('animais')->where('id', $mae)->update(['identificacao' => '0007']);
        $this->recusaDescer('identificacao', '1 animal(is) com identificação preenchida');
        $this->assertSame('0007', DB::table('animais')->where('id', $mae)->value('identificacao'));
        $this->assertTrue(Schema::hasColumn('animais', 'identificacao'));
        DB::table('animais')->where('id', $mae)->update(['identificacao' => null]);
        $this->descerTodas();
        $this->assertSame(3, DB::table('animais')->count());
        $this->assertSame(1, DB::table('mortes')->where('id', $morte)->count());
        $this->assertSame('vaca', DB::table('reclassificacoes_categoria')->where('id', $categoria)->value('categoria_nova'));
        $this->assertSame('cria', DB::table('reclassificacoes_finalidade')->where('id', $finalidade)->value('finalidade_nova'));
        $this->assertSame('2026-12-06 01:30:00', substr((string) DB::table('transferencias_fazenda')->where('id', $transferencia)->value('data_transferencia'), 0, 19));
        $this->assertSame(1, DB::table('nascimentos')->where('id', $nascimento)->count());
        $this->assertSame(1, DB::table('configuracoes_fazenda')->where('fazenda_id', $origem->id)->count());

        $this->subirTodas();
        $this->assertSame(3, DB::table('animais')->count());
        $this->assertSame('2026-12-05', substr((string) DB::table('transferencias_fazenda')->where('id', $transferencia)->value('data'), 0, 10));
    }

    public function test_o_down_para_com_nascimento_com_mae_ou_modo_e_desce_sem_eles_derrubando_a_chave_estrangeira(): void
    {
        $fazenda = $this->fazenda();
        $mae = $this->animal($fazenda);
        $nascimento = DB::table('nascimentos')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode([]), 'data_nascimento' => '2026-12-01 08:00:00',
            'chave_idempotencia' => 'n-1', 'mae_id' => $mae, 'mortos' => 0, 'modo' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Só a mãe guardada: para.
        $this->recusaDescer('trocas', '1 nascimento(s) com a mãe ou o modo de registro guardado');
        $this->assertSame($mae, (int) DB::table('nascimentos')->where('id', $nascimento)->value('mae_id'));
        $this->assertTrue(Schema::hasColumns('nascimentos', ['mae_id', 'mortos', 'modo']));

        // Só o modo guardado: para.
        DB::table('nascimentos')->where('id', $nascimento)->update(['mae_id' => null, 'modo' => 'um_a_um']);
        $this->recusaDescer('trocas', '1 nascimento(s) com a mãe ou o modo de registro guardado');
        $this->assertSame('um_a_um', DB::table('nascimentos')->where('id', $nascimento)->value('modo'));

        // Controle: sem a mãe e sem o modo, desce (a chave estrangeira cai antes da coluna) e sobe de novo.
        DB::table('nascimentos')->where('id', $nascimento)->update(['modo' => null]);
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasColumn('nascimentos', 'mae_id'));
        $this->assertSame(1, DB::table('nascimentos')->where('id', $nascimento)->count());

        $this->migracao('trocas')->up();
        $this->assertTrue(Schema::hasColumns('nascimentos', ['mae_id', 'mortos', 'modo']));
        $this->assertNull(DB::table('nascimentos')->where('id', $nascimento)->value('mae_id'));
    }

    public function test_o_down_para_com_nascimento_de_nascido_morto_e_desce_com_mortos_zero(): void
    {
        $fazenda = $this->fazenda();
        $nascimento = DB::table('nascimentos')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode([]), 'data_nascimento' => '2026-12-01 08:00:00',
            'chave_idempotencia' => 'n-1', 'mae_id' => null, 'mortos' => 2, 'modo' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('trocas', '1 nascimento(s) com nascido morto');
        $this->assertSame(2, (int) DB::table('nascimentos')->where('id', $nascimento)->value('mortos'));
        $this->assertTrue(Schema::hasColumn('nascimentos', 'mae_id'));
        $this->assertTrue(Schema::hasColumn('transferencia_animal', 'lote_id'));

        // Controle: com mortos = 0 a mesma linha desce.
        DB::table('nascimentos')->where('id', $nascimento)->update(['mortos' => 0]);
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasColumn('nascimentos', 'mortos'));
        $this->assertSame(1, DB::table('nascimentos')->where('id', $nascimento)->count());
    }

    public function test_o_down_para_com_a_transferencia_que_guardou_o_lote_e_desce_sem_ele(): void
    {
        $origem = $this->fazenda('Origem');
        $destino = $this->fazenda('Destino', 'SP');
        $lote = DB::table('lotes')->insertGetId([
            'fazenda_id' => $origem->id, 'nome' => 'Lote A',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $saiu = $this->animal($origem, 'transferido');
        $chegou = $this->animal($destino);
        $transferencia = DB::table('transferencias_fazenda')->insertGetId([
            'fazenda_origem_id' => $origem->id, 'fazenda_destino_id' => $destino->id, 'chave_idempotencia' => 't-1',
            'data_transferencia' => '2026-12-06 01:30:00', 'data' => '2026-12-05', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $linha = DB::table('transferencia_animal')->insertGetId([
            'transferencia_id' => $transferencia, 'animal_origem_id' => $saiu, 'animal_destino_id' => $chegou,
            'lote_id' => $lote, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('trocas', '1 animal(is) transferido(s) com o lote de antes guardado');
        $this->assertSame($lote, (int) DB::table('transferencia_animal')->where('id', $linha)->value('lote_id'));
        $this->assertTrue(Schema::hasColumn('nascimentos', 'mae_id'));

        // Controle: a mesma transferência sem o lote (animal que não era de lote) desce.
        DB::table('transferencia_animal')->where('id', $linha)->update(['lote_id' => null]);
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasColumn('transferencia_animal', 'lote_id'));
        $this->assertSame(1, DB::table('transferencia_animal')->where('id', $linha)->count());
        $this->migracao('trocas')->up();
        $this->assertNull(DB::table('transferencia_animal')->where('id', $linha)->value('lote_id'));
    }

    public function test_o_down_para_com_a_transferencia_de_dia_informado_diferente_do_registro_e_desce_com_o_mesmo_dia(): void
    {
        $origem = $this->fazenda('Origem');
        $destino = $this->fazenda('Destino', 'SP');
        $transferencia = DB::table('transferencias_fazenda')->insertGetId([
            'fazenda_origem_id' => $origem->id, 'fazenda_destino_id' => $destino->id, 'chave_idempotencia' => 't-dia',
            'data_transferencia' => '2026-12-06 14:00:00', 'data' => '2026-12-02', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('trocas', '1 transferência(s) com o dia informado diferente do dia do registro');
        $this->assertSame('2026-12-02', Carbon::parse(DB::table('transferencias_fazenda')->where('id', $transferencia)->value('data'))->format('Y-m-d'));
        $this->assertTrue(Schema::hasColumn('transferencias_fazenda', 'data'));

        // Controle: com o dia igual ao do registro (14:00 UTC é 10:00 em MT, ainda dia 06), desce, e o up refaz o mesmo dia.
        DB::table('transferencias_fazenda')->where('id', $transferencia)->update(['data' => '2026-12-06']);
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasColumn('transferencias_fazenda', 'data'));
        $this->migracao('trocas')->up();
        $this->assertSame('2026-12-06', Carbon::parse(DB::table('transferencias_fazenda')->where('id', $transferencia)->value('data'))->format('Y-m-d'));
    }

    public function test_o_down_para_com_troca_mesmo_desfeita_e_desce_sem_troca(): void
    {
        $fazenda = $this->fazenda();
        $troca = DB::table('trocas_animais')->insertGetId([
            'fazenda_id' => $fazenda->id, 'contraparte' => 'Seu Joaquim', 'dia' => '2026-12-02', 'valor_combinado' => 900,
            'saem' => json_encode([]), 'entram' => json_encode([]),
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => 'tr-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Nenhum animal está `trocado` (a troca foi desfeita): só a linha da troca segura a descida.
        $this->recusaDescer('trocas', '1 troca(s) registrada(s)');
        $this->assertSame(1, DB::table('trocas_animais')->where('id', $troca)->count());

        DB::table('trocas_animais')->where('id', $troca)->delete();
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasTable('trocas_animais'));
    }

    public function test_o_down_das_saidas_para_com_morte_com_observacao_e_desce_sem_ela(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda, 'morto');
        $morte = $this->morte($fazenda, [$animal], 'm-1', ['observacao' => 'Achada no pasto do fundo.']);

        $this->recusaDescer('saidas', '1 morte(s) com observação');
        $this->assertSame('Achada no pasto do fundo.', DB::table('mortes')->where('id', $morte)->value('observacao'));
        $this->assertTrue(Schema::hasTable('voltas_ao_rebanho'));

        DB::table('mortes')->where('id', $morte)->update(['observacao' => null]);
        $this->migracao('saidas')->down();
        $this->assertFalse(Schema::hasColumn('mortes', 'observacao'));
        $this->assertSame(1, DB::table('mortes')->where('id', $morte)->count());
    }

    public function test_o_down_das_desmamas_para_com_desmama_ou_antes_preenchido_e_desce_sem_eles(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda);
        $desmama = DB::table('desmamas')->insertGetId([
            'fazenda_id' => $fazenda->id, 'dia' => '2026-12-02', 'animal_ids' => json_encode([$animal]), 'valores' => json_encode([]),
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => 'd-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('desmamas', '1 desmama(s) registrada(s)');
        $this->assertSame(1, DB::table('desmamas')->where('id', $desmama)->count());
        $this->assertTrue(Schema::hasColumn('reclassificacoes_categoria', 'antes'));

        // Controle: sem a desmama, e com mudança sem `antes`, desce.
        DB::table('desmamas')->where('id', $desmama)->delete();
        $categoria = DB::table('reclassificacoes_categoria')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode([$animal]), 'categoria_nova' => 'vaca',
            'chave_idempotencia' => 'rc-1', 'data' => '2026-12-02', 'antes' => json_encode([['animal_id' => $animal, 'categoria' => 'novilha']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->recusaDescer('desmamas', '1 mudança(s) em reclassificacoes_categoria com o valor de antes');
        $this->assertTrue(Schema::hasColumn('reclassificacoes_categoria', 'antes'));

        DB::table('reclassificacoes_categoria')->where('id', $categoria)->update(['antes' => null]);
        $finalidade = DB::table('reclassificacoes_finalidade')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_ids' => json_encode([$animal]), 'finalidade_nova' => 'cria',
            'chave_idempotencia' => 'rf-1', 'data' => '2026-12-02', 'antes' => json_encode([['animal_id' => $animal, 'finalidade' => 'corte']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->recusaDescer('desmamas', '1 mudança(s) em reclassificacoes_finalidade com o valor de antes');

        DB::table('reclassificacoes_finalidade')->where('id', $finalidade)->update(['antes' => null]);
        $this->migracao('desmamas')->down();
        $this->assertFalse(Schema::hasTable('desmamas'));
        $this->assertSame(1, DB::table('reclassificacoes_categoria')->where('id', $categoria)->count());
    }

    public function test_o_down_da_identificacao_para_com_custo_estimado_ou_valor_de_desmama_e_desce_sem_eles(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda, 'ativo', ['custo_e_estimativa' => true]);

        $this->recusaDescer('identificacao', '1 animal(is) com custo estimado');
        $this->assertSame(1, (int) DB::table('animais')->where('id', $animal)->value('custo_e_estimativa'));
        $this->assertTrue(Schema::hasColumn('animais', 'custo_e_estimativa'));

        DB::table('animais')->where('id', $animal)->update(['custo_e_estimativa' => false]);
        DB::table('configuracoes_fazenda')->insert([
            'fazenda_id' => $fazenda->id, 'unidade_area' => 'hectare', 'valor_desmama_femea' => 1850.50,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->recusaDescer('identificacao', '1 fazenda(s) com valor de desmama');
        $this->assertTrue(Schema::hasColumn('configuracoes_fazenda', 'valor_desmama_femea'));

        // Controle: sem o custo estimado, sem o valor e sem identificação, desce.
        DB::table('configuracoes_fazenda')->where('fazenda_id', $fazenda->id)->update(['valor_desmama_femea' => null]);
        $this->migracao('identificacao')->down();
        $this->assertFalse(Schema::hasColumn('animais', 'identificacao'));
        $this->assertSame(1, DB::table('animais')->where('id', $animal)->count());
    }

    public function test_o_down_das_saidas_para_com_sumico_ou_animal_sumido_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda, 'sumido');
        $morte = $this->morte($fazenda, [$animal], 'm-1', ['tipo' => 'sumico']);

        $this->recusaDescer('saidas', '1 sumiço(s)');
        $this->assertSame('sumico', DB::table('mortes')->where('id', $morte)->value('tipo'));
        $this->assertTrue(Schema::hasTable('voltas_ao_rebanho'));

        // Só o animal sumido, sem a linha de sumiço, também para.
        DB::table('mortes')->where('id', $morte)->update(['tipo' => 'morte']);
        $this->recusaDescer('saidas', '1 animal(is) sumido(s)');
        $this->assertTrue(Schema::hasColumn('mortes', 'tipo'));

        // Resolvido o estado, desce e sobe.
        DB::table('animais')->where('id', $animal)->update(['status' => 'ativo']);
        $this->migracao('saidas')->down();
        $this->assertFalse(Schema::hasTable('voltas_ao_rebanho'));
        $this->assertSame(1, DB::table('mortes')->where('id', $morte)->count());
        $this->migracao('saidas')->up();
        $this->assertSame('morte', DB::table('mortes')->where('id', $morte)->value('tipo'));
    }

    public function test_o_down_da_troca_para_com_animal_trocado_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda, 'trocado');
        $troca = DB::table('trocas_animais')->insertGetId([
            'fazenda_id' => $fazenda->id, 'contraparte' => 'Seu Joaquim', 'dia' => '2026-12-02', 'valor_combinado' => 1500,
            'saem' => json_encode([['animal_id' => $animal, 'valor' => 1500]]), 'entram' => json_encode([]),
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => 'tr-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->recusaDescer('trocas', '1 animal(is) trocado(s)');
        $this->assertSame(1, DB::table('trocas_animais')->where('id', $troca)->count());
        $this->assertTrue(Schema::hasColumn('nascimentos', 'mae_id'));
        $this->assertTrue(Schema::hasColumn('transferencias_fazenda', 'data'));

        // Com o animal de volta, a linha da troca ainda segura (LC2.35); sem ela, desce.
        DB::table('animais')->where('id', $animal)->update(['status' => 'ativo']);
        $this->recusaDescer('trocas', '1 troca(s) registrada(s)');
        DB::table('trocas_animais')->where('id', $troca)->delete();
        $this->migracao('trocas')->down();
        $this->assertFalse(Schema::hasTable('trocas_animais'));
        $this->migracao('trocas')->up();
        $this->assertTrue(Schema::hasTable('trocas_animais'));
    }

    public function test_o_banco_recusa_a_mesma_chave_na_volta_na_desmama_e_na_troca(): void
    {
        $fazenda = $this->fazenda();
        $usuario = $this->usuario()->id;
        $animal = $this->animal($fazenda);
        $morte = $this->morte($fazenda, [$animal], 'm-1');

        $volta = fn (string $chave) => DB::table('voltas_ao_rebanho')->insert([
            'fazenda_id' => $fazenda->id, 'animal_id' => $animal, 'morte_id' => $morte, 'dia' => '2026-12-02',
            'usuario_id' => $usuario, 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $desmama = fn (string $chave) => DB::table('desmamas')->insert([
            'fazenda_id' => $fazenda->id, 'dia' => '2026-12-02', 'animal_ids' => json_encode([$animal]), 'valores' => json_encode([]),
            'usuario_id' => $usuario, 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $troca = fn (string $chave) => DB::table('trocas_animais')->insert([
            'fazenda_id' => $fazenda->id, 'contraparte' => 'X', 'dia' => '2026-12-02', 'valor_combinado' => 0,
            'saem' => json_encode([]), 'entram' => json_encode([]),
            'usuario_id' => $usuario, 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([$volta, $desmama, $troca] as $grava) {
            $grava('k1');
            $grava('k2');
            try {
                $grava('k1');
                $this->fail('a mesma chave não grava duas vezes');
            } catch (QueryException) {
            }
        }
    }
}
