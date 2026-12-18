<?php

namespace Tests\Feature\VerticalPesagem;

use App\Models\Animal;
use App\Models\ConversaoInsumo;
use App\Models\Desfazer;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\LoteOperacao;
use App\Models\SessaoPesagem;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.03, DE14, LP31, LP33): as duas migrações do pacote sobem, descem e sobem, sem perder dado das
 * tabelas antigas, e o down() que não cabe PARA com uma frase e não apaga nada. Molde: `VerticalDesfazer/MigracaoDesfazerTest`.
 */
class MigracaoPesagemLoteEstoqueTest extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVOS = [
        'pesagem' => '2026_12_17_100001_pesagens_em_sessao_e_lotes.php',
        'estoque' => '2026_12_17_100002_insumo_em_embalagem.php',
    ];

    private ?Usuario $usuario = null;

    private function migracao(string $nome): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVOS[$nome];
    }

    private function usuario(): Usuario
    {
        return $this->usuario ??= app(AuthService::class)->registrar('Marta', 'marta@fazenda.com', null, 'senha123');
    }

    private function fazenda(string $nome = 'Fazenda Boa Vista'): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'MT']);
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

    private function dois(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    private function lote(Fazenda $fazenda, string $nome): Lote
    {
        return Lote::create(['fazenda_id' => $fazenda->id, 'nome' => $nome]);
    }

    private function animal(Fazenda $fazenda, ?Lote $lote = null): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => $lote?->id, 'custo_aquisicao' => 0, 'status' => 'ativo']);
    }

    private function pesagemAntiga(Fazenda $fazenda, Animal $animal, float $peso, string $dia, string $chave): int
    {
        return DB::table('pesagens')->insertGetId([
            'fazenda_id' => $fazenda->id, 'animal_id' => $animal->id, 'peso' => $peso, 'data_pesagem' => $dia.' 08:00:00',
            'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sessao(Fazenda $fazenda, ?Lote $lote = null, string $chave = 's1'): SessaoPesagem
    {
        return SessaoPesagem::create([
            'fazenda_id' => $fazenda->id, 'lote_id' => $lote?->id, 'data' => '2026-12-10', 'modo' => 'media',
            'peso_total' => 14700.5, 'quantidade' => 42, 'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => $chave,
        ]);
    }

    private function operacao(Fazenda $fazenda, Lote $origem, Lote $destino, string $chave = 'o1'): LoteOperacao
    {
        return LoteOperacao::create([
            'fazenda_id' => $fazenda->id, 'tipo' => 'dividir', 'lote_origem_id' => $origem->id, 'lote_destino_id' => $destino->id,
            'animal_ids' => [1, 2], 'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => $chave,
        ]);
    }

    private function insumo(Fazenda $fazenda, string $nome = 'Vermífugo', float $quantidade = 12.5, float $valor = 42, string $unidade = 'frasco'): Insumo
    {
        return Insumo::create(['fazenda_id' => $fazenda->id, 'nome' => $nome, 'quantidade' => $quantidade, 'valor_referencia' => $valor, 'unidade' => $unidade]);
    }

    private function itemDeCompra(Fazenda $fazenda, Insumo $insumo, float $quantidade, float $valor, string $chave = 'ci-1'): int
    {
        $fornecedor = DB::table('fornecedores')->insertGetId(['nome' => 'Casa do Pasto '.$chave, 'fazenda_dona_id' => $fazenda->id, 'created_at' => now(), 'updated_at' => now()]);
        $compra = DB::table('compras_insumo')->insertGetId([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor, 'chave_idempotencia' => $chave,
            'data_compra' => '2026-12-01', 'valor_total' => $quantidade * $valor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('compra_insumo_itens')->insertGetId([
            'compra_insumo_id' => $compra, 'insumo_id' => $insumo->id, 'quantidade' => $quantidade, 'valor_unitario' => $valor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function consumo(Fazenda $fazenda, Insumo $insumo, float $quantidade, string $chave = 'cn-1'): int
    {
        return DB::table('consumos_insumo')->insertGetId([
            'fazenda_id' => $fazenda->id, 'insumo_id' => $insumo->id, 'quantidade' => $quantidade, 'data_consumo' => '2026-12-05 09:00:00',
            'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function conversao(Fazenda $fazenda, Insumo $insumo, string $chave = 'cv-1'): ConversaoInsumo
    {
        return ConversaoInsumo::create([
            'fazenda_id' => $fazenda->id, 'insumo_id' => $insumo->id, 'unidade_antes' => 'frasco', 'unidade_depois' => 'dose',
            'quantidade_por_embalagem' => 50, 'quantidade_antes' => 12.5, 'quantidade_depois' => 625, 'valor_referencia_antes' => 42,
            'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => $chave,
        ]);
    }

    private function aoDescerRecusa(string $nome, string $trecho): void
    {
        try {
            $this->migracao($nome)->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
            $this->assertStringContainsString('Nada foi apagado', $e->getMessage());
        }
    }

    // ---------- 100001: a pesagem em sessão e as operações de lote ----------

    public function test_a_100001_sobe_com_tabelas_colunas_e_indices(): void
    {
        foreach (['id', 'fazenda_id', 'lote_id', 'data', 'modo', 'peso_total', 'quantidade', 'compra_id', 'usuario_id', 'validado_por', 'chave_idempotencia', 'created_at', 'updated_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('sessoes_pesagem', $coluna), "sessoes_pesagem.{$coluna}");
        }
        foreach (['id', 'fazenda_id', 'tipo', 'lote_origem_id', 'lote_destino_id', 'animal_ids', 'usuario_id', 'chave_idempotencia', 'created_at', 'updated_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('lote_operacoes', $coluna), "lote_operacoes.{$coluna}");
        }
        $this->assertTrue(Schema::hasColumn('pesagens', 'sessao_pesagem_id'));
        $this->assertTrue(Schema::hasColumn('pesagens', 'media'));
        $this->assertFalse(Schema::hasColumn('pesagens', 'marca'), 'a marca é `media` (LP4)');
        $this->assertTrue(Schema::hasColumn('lote_historico', 'lote_operacao_id'));

        $chave = $this->indice('sessoes_pesagem', 'sessoes_pesagem_fazenda_chave_unique');
        $this->assertNotNull($chave);
        $this->assertTrue($chave['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $chave['columns']);

        $dia = $this->indice('sessoes_pesagem', 'sessoes_pesagem_fazenda_data_index');
        $this->assertNotNull($dia);
        $this->assertSame(['fazenda_id', 'data'], $dia['columns']);

        $porSessao = $this->indice('pesagens', 'pesagens_sessao_pesagem_index');
        $this->assertNotNull($porSessao);
        $this->assertSame(['sessao_pesagem_id'], $porSessao['columns']);

        $chaveOperacao = $this->indice('lote_operacoes', 'lote_operacoes_fazenda_chave_unique');
        $this->assertNotNull($chaveOperacao);
        $this->assertTrue($chaveOperacao['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $chaveOperacao['columns']);
    }

    public function test_a_100001_sobe_sem_perder_dado_e_as_pesagens_antigas_ficam_sem_sessao_e_sem_media(): void
    {
        $migracao = $this->migracao('pesagem');
        $migracao->down();

        $fazenda = $this->fazenda();
        $lote = $this->lote($fazenda, 'Garrotes');
        $a = $this->animal($fazenda, $lote);
        $b = $this->animal($fazenda);
        $p1 = $this->pesagemAntiga($fazenda, $a, 348.5, '2026-11-02', 'p-1');
        $p2 = $this->pesagemAntiga($fazenda, $b, 412.25, '2026-11-20', 'p-2');
        DB::table('lote_historico')->insert([
            'fazenda_id' => $fazenda->id, 'lote_id' => $lote->id, 'usuario_id' => $this->usuario()->id, 'tipo' => 'entrada',
            'animal_ids' => json_encode([$a->id]), 'chave_idempotencia' => 'h-1', 'created_at' => now(),
        ]);

        $migracao->up();

        $this->assertSame(2, DB::table('pesagens')->count());
        $this->assertSame('348.50', $this->dois(DB::table('pesagens')->where('id', $p1)->value('peso')));
        $this->assertSame('412.25', $this->dois(DB::table('pesagens')->where('id', $p2)->value('peso')));
        $this->assertSame('2026-11-02', substr((string) DB::table('pesagens')->where('id', $p1)->value('data_pesagem'), 0, 10));
        $this->assertSame('2026-11-20', substr((string) DB::table('pesagens')->where('id', $p2)->value('data_pesagem'), 0, 10));
        foreach ([$p1, $p2] as $id) {
            $this->assertNull(DB::table('pesagens')->where('id', $id)->value('sessao_pesagem_id'));
            $this->assertEquals(0, DB::table('pesagens')->where('id', $id)->value('media'));
        }
        $this->assertSame(1, DB::table('lote_historico')->count());
        $this->assertNull(DB::table('lote_historico')->value('lote_operacao_id'));
        $this->assertSame($lote->id, (int) DB::table('animais')->where('id', $a->id)->value('lote_id'));
        $this->assertNull(DB::table('animais')->where('id', $b->id)->value('lote_id'));
    }

    public function test_a_100001_desce_sem_dado_novo_sem_perder_o_antigo_e_sobe_de_novo(): void
    {
        $migracao = $this->migracao('pesagem');
        $fazenda = $this->fazenda();
        $lote = $this->lote($fazenda, 'Novilhas');
        $animal = $this->animal($fazenda, $lote);
        $p1 = $this->pesagemAntiga($fazenda, $animal, 301.75, '2026-10-15', 'p-1');
        $p2 = $this->pesagemAntiga($fazenda, $animal, 322.4, '2026-11-15', 'p-2');

        $migracao->down();
        $this->assertFalse(Schema::hasTable('sessoes_pesagem'));
        $this->assertFalse(Schema::hasTable('lote_operacoes'));
        $this->assertFalse(Schema::hasColumn('pesagens', 'sessao_pesagem_id'));
        $this->assertFalse(Schema::hasColumn('pesagens', 'media'));
        $this->assertFalse(Schema::hasColumn('lote_historico', 'lote_operacao_id'));
        $this->assertSame(2, DB::table('pesagens')->count(), 'descer não apaga pesagem');
        $this->assertSame('301.75', $this->dois(DB::table('pesagens')->where('id', $p1)->value('peso')));
        $this->assertSame('322.40', $this->dois(DB::table('pesagens')->where('id', $p2)->value('peso')));
        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertSame(1, DB::table('animais')->count());

        $migracao->up();
        $this->assertTrue(Schema::hasTable('sessoes_pesagem'));
        $this->assertTrue(Schema::hasTable('lote_operacoes'));
        $this->assertNotNull($this->indice('pesagens', 'pesagens_sessao_pesagem_index'));
        $this->assertSame(2, DB::table('pesagens')->count());

        $migracao->down();
        $migracao->up();
        $this->assertTrue(Schema::hasColumn('lote_historico', 'lote_operacao_id'));
    }

    public function test_a_100001_para_com_uma_frase_se_houver_sessao_de_pesagem(): void
    {
        $fazenda = $this->fazenda();
        $sessao = $this->sessao($fazenda);

        $this->aoDescerRecusa('pesagem', '1 sessão(ões) de pesagem');

        $this->assertTrue(Schema::hasTable('sessoes_pesagem'));
        $this->assertTrue(Schema::hasColumn('pesagens', 'sessao_pesagem_id'));
        $this->assertSame(1, DB::table('sessoes_pesagem')->where('id', $sessao->id)->count());
    }

    public function test_a_100001_para_com_uma_frase_se_houver_operacao_de_lote_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $origem = $this->lote($fazenda, 'Garrotes');
        $novo = $this->lote($fazenda, 'Garrotes 2');
        $this->operacao($fazenda, $origem, $novo);

        $this->aoDescerRecusa('pesagem', '1 operação(ões) de lote');

        $this->assertTrue(Schema::hasTable('lote_operacoes'));
        $this->assertTrue(Schema::hasColumn('lote_historico', 'lote_operacao_id'));
        $this->assertSame(1, DB::table('lote_operacoes')->count());
        $this->assertSame(2, DB::table('lotes')->count());
    }

    public function test_a_chave_da_sessao_e_da_operacao_nao_se_repete_na_mesma_fazenda_mas_vale_em_outra(): void
    {
        $fazenda = $this->fazenda();
        $outra = $this->fazenda('Fazenda Vista Alegre');
        $origem = $this->lote($fazenda, 'A');
        $novo = $this->lote($fazenda, 'B');
        $this->sessao($fazenda);
        $this->sessao($outra);
        $this->operacao($fazenda, $origem, $novo);

        $this->assertSame(2, DB::table('sessoes_pesagem')->count(), 'a mesma chave em outra fazenda é outra sessão');

        try {
            $this->sessao($fazenda);
            $this->fail('a chave da sessão se repetiu');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(QueryException::class);
        $this->operacao($fazenda, $origem, $novo);
    }

    public function test_a_sessao_e_a_operacao_sao_imutaveis(): void
    {
        $fazenda = $this->fazenda();
        $sessao = $this->sessao($fazenda);
        $operacao = $this->operacao($fazenda, $this->lote($fazenda, 'A'), $this->lote($fazenda, 'B'));

        try {
            $sessao->update(['quantidade' => 10]);
            $this->fail('a sessão mudou');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(LogicException::class);
        $operacao->update(['animal_ids' => [9]]);
    }

    // ---------- 100002: o insumo em embalagem ----------

    public function test_a_100002_sobe_com_tabela_colunas_e_indices(): void
    {
        foreach (['embalagem', 'embalagem_plural', 'quantidade_por_embalagem', 'preco_embalagem_referencia'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('insumos', $coluna), "insumos.{$coluna}");
        }
        $this->assertTrue(Schema::hasColumn('compra_insumo_itens', 'quantidade_embalagens'));
        $this->assertTrue(Schema::hasColumn('compra_insumo_itens', 'preco_embalagem'));
        $this->assertTrue(Schema::hasColumn('consumos_insumo', 'finalidade'));
        $this->assertFalse(Schema::hasColumn('consumos_insumo', 'unidade'), 'LP29: sem consumos_insumo.unidade');
        foreach (['id', 'fazenda_id', 'insumo_id', 'unidade_antes', 'unidade_depois', 'quantidade_por_embalagem', 'quantidade_antes', 'quantidade_depois', 'valor_referencia_antes', 'ultimo_item_compra_id', 'ultimo_consumo_id', 'ultima_compra_desfeita_id', 'ultimo_desfazer_id', 'usuario_id', 'chave_idempotencia', 'created_at', 'updated_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('conversoes_insumo', $coluna), "conversoes_insumo.{$coluna}");
        }

        $chave = $this->indice('conversoes_insumo', 'conversoes_insumo_fazenda_chave_unique');
        $this->assertNotNull($chave);
        $this->assertTrue($chave['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $chave['columns']);

        $insumo = $this->indice('conversoes_insumo', 'conversoes_insumo_insumo_index');
        $this->assertNotNull($insumo);
        $this->assertSame(['insumo_id'], $insumo['columns']);
    }

    public function test_a_100002_sobe_sem_perder_dado_e_o_cadastro_antigo_fica_sem_embalagem(): void
    {
        $migracao = $this->migracao('estoque');
        $migracao->down();

        $fazenda = $this->fazenda();
        $vermifugo = $this->insumo($fazenda, 'Vermífugo', 12.5, 42, 'frasco');
        $arame = $this->insumo($fazenda, 'Arame', 3000.75, 0.62, 'm');
        $item1 = $this->itemDeCompra($fazenda, $vermifugo, 10, 40, 'ci-1');
        $item2 = $this->itemDeCompra($fazenda, $arame, 5000, 0.6, 'ci-2');
        $uso1 = $this->consumo($fazenda, $vermifugo, 2.5, 'cn-1');
        $uso2 = $this->consumo($fazenda, $arame, 1200.25, 'cn-2');

        $migracao->up();

        $this->assertSame(2, DB::table('insumos')->count());
        $this->assertSame('12.50', $this->dois(DB::table('insumos')->where('id', $vermifugo->id)->value('quantidade')));
        $this->assertSame('3000.75', $this->dois(DB::table('insumos')->where('id', $arame->id)->value('quantidade')));
        $this->assertSame('42.00', $this->dois(DB::table('insumos')->where('id', $vermifugo->id)->value('valor_referencia')));
        $this->assertSame('0.62', $this->dois(DB::table('insumos')->where('id', $arame->id)->value('valor_referencia')));
        $this->assertSame('frasco', DB::table('insumos')->where('id', $vermifugo->id)->value('unidade'));
        $this->assertSame('m', DB::table('insumos')->where('id', $arame->id)->value('unidade'));
        foreach (DB::table('insumos')->get() as $linha) {
            $this->assertNull($linha->embalagem);
            $this->assertNull($linha->embalagem_plural);
            $this->assertNull($linha->quantidade_por_embalagem);
            $this->assertNull($linha->preco_embalagem_referencia);
        }

        $this->assertSame('40.00', $this->dois(DB::table('compra_insumo_itens')->where('id', $item1)->value('valor_unitario')));
        $this->assertSame('5000.00', $this->dois(DB::table('compra_insumo_itens')->where('id', $item2)->value('quantidade')));
        $this->assertNull(DB::table('compra_insumo_itens')->where('id', $item1)->value('quantidade_embalagens'));
        $this->assertNull(DB::table('compra_insumo_itens')->where('id', $item2)->value('preco_embalagem'));

        $this->assertSame('2.50', $this->dois(DB::table('consumos_insumo')->where('id', $uso1)->value('quantidade')));
        $this->assertSame('1200.25', $this->dois(DB::table('consumos_insumo')->where('id', $uso2)->value('quantidade')));
        $this->assertNull(DB::table('consumos_insumo')->where('id', $uso1)->value('finalidade'));
        $this->assertSame(0, DB::table('conversoes_insumo')->count());
    }

    public function test_a_100002_desce_sem_dado_novo_sem_perder_o_antigo_e_sobe_de_novo(): void
    {
        $migracao = $this->migracao('estoque');
        $fazenda = $this->fazenda();
        $vermifugo = $this->insumo($fazenda, 'Vermífugo', 12.5, 42, 'frasco');
        $sal = $this->insumo($fazenda, 'Sal mineral', 80, 3.15, 'saco');
        $this->itemDeCompra($fazenda, $vermifugo, 10, 40, 'ci-1');
        $this->consumo($fazenda, $sal, 4, 'cn-1');

        $migracao->down();
        $this->assertFalse(Schema::hasTable('conversoes_insumo'));
        foreach (['embalagem', 'embalagem_plural', 'quantidade_por_embalagem', 'preco_embalagem_referencia'] as $coluna) {
            $this->assertFalse(Schema::hasColumn('insumos', $coluna), $coluna);
        }
        $this->assertFalse(Schema::hasColumn('compra_insumo_itens', 'quantidade_embalagens'));
        $this->assertFalse(Schema::hasColumn('compra_insumo_itens', 'preco_embalagem'));
        $this->assertFalse(Schema::hasColumn('consumos_insumo', 'finalidade'));
        $this->assertSame(2, DB::table('insumos')->count(), 'descer não apaga insumo');
        $this->assertSame('12.50', $this->dois(DB::table('insumos')->where('id', $vermifugo->id)->value('quantidade')));
        $this->assertSame('80.00', $this->dois(DB::table('insumos')->where('id', $sal->id)->value('quantidade')));
        $this->assertSame(1, DB::table('compra_insumo_itens')->count());
        $this->assertSame(1, DB::table('consumos_insumo')->count());

        $migracao->up();
        $this->assertTrue(Schema::hasTable('conversoes_insumo'));
        $this->assertTrue(Schema::hasColumn('consumos_insumo', 'finalidade'));
        $this->assertNotNull($this->indice('conversoes_insumo', 'conversoes_insumo_fazenda_chave_unique'));

        $migracao->down();
        $migracao->up();
        $this->assertTrue(Schema::hasColumn('insumos', 'preco_embalagem_referencia'));
    }

    public function test_a_100002_para_com_uma_frase_se_houver_conversao(): void
    {
        $fazenda = $this->fazenda();
        $this->conversao($fazenda, $this->insumo($fazenda));

        $this->aoDescerRecusa('estoque', '1 conversão(ões) de unidade');

        $this->assertTrue(Schema::hasTable('conversoes_insumo'));
        $this->assertSame(1, DB::table('conversoes_insumo')->count());
    }

    /** @return array<string, array{0: string}> */
    public static function colunasDeEmbalagem(): array
    {
        return [
            'embalagem' => ['embalagem'],
            'plural da embalagem' => ['embalagem_plural'],
            'quanto vem na embalagem' => ['quantidade_por_embalagem'],
            'preço da embalagem' => ['preco_embalagem_referencia'],
        ];
    }

    #[DataProvider('colunasDeEmbalagem')]
    public function test_a_100002_para_se_um_insumo_tem_qualquer_dado_de_embalagem(string $coluna): void
    {
        $fazenda = $this->fazenda();
        $insumo = $this->insumo($fazenda);
        DB::table('insumos')->where('id', $insumo->id)->update([$coluna => str_starts_with($coluna, 'embalagem') ? 'bola' : 620]);

        $this->aoDescerRecusa('estoque', '1 insumo(s) com embalagem cadastrada');

        $this->assertTrue(Schema::hasColumn('insumos', $coluna));
        $this->assertSame(1, DB::table('insumos')->count());
    }

    public function test_a_100002_para_se_um_item_foi_comprado_em_embalagens(): void
    {
        $fazenda = $this->fazenda();
        $insumo = $this->insumo($fazenda);
        $item = $this->itemDeCompra($fazenda, $insumo, 10000, 0.62);
        DB::table('compra_insumo_itens')->where('id', $item)->update(['quantidade_embalagens' => 10, 'preco_embalagem' => 620]);

        $this->aoDescerRecusa('estoque', '1 item(ns) de compra em embalagens');

        $this->assertTrue(Schema::hasColumn('compra_insumo_itens', 'quantidade_embalagens'));
        $this->assertSame(10, (int) DB::table('compra_insumo_itens')->where('id', $item)->value('quantidade_embalagens'));
    }

    public function test_a_100002_para_se_um_uso_tem_finalidade_e_nao_apaga_nada(): void
    {
        $fazenda = $this->fazenda();
        $insumo = $this->insumo($fazenda);
        $livre = $this->consumo($fazenda, $insumo, 1, 'cn-1');
        $comFinalidade = $this->consumo($fazenda, $insumo, 2, 'cn-2');
        DB::table('consumos_insumo')->where('id', $comFinalidade)->update(['finalidade' => 'Cerca do pasto 3']);

        $this->aoDescerRecusa('estoque', '1 uso(s) de insumo com finalidade');

        $this->assertTrue(Schema::hasColumn('consumos_insumo', 'finalidade'));
        $this->assertSame(2, DB::table('consumos_insumo')->count());
        $this->assertSame('Cerca do pasto 3', DB::table('consumos_insumo')->where('id', $comFinalidade)->value('finalidade'));
        $this->assertNull(DB::table('consumos_insumo')->where('id', $livre)->value('finalidade'));
    }

    public function test_a_conversao_guarda_os_limites_e_a_chave_nao_se_repete_na_mesma_fazenda(): void
    {
        $fazenda = $this->fazenda();
        $insumo = $this->insumo($fazenda);
        $item = $this->itemDeCompra($fazenda, $insumo, 10, 40);
        $consumo = $this->consumo($fazenda, $insumo, 2);
        $conversao = $this->conversao($fazenda, $insumo);
        DB::table('conversoes_insumo')->where('id', $conversao->id)->update(['ultimo_item_compra_id' => $item, 'ultimo_consumo_id' => $consumo]);

        $linha = DB::table('conversoes_insumo')->where('id', $conversao->id)->first();
        $this->assertSame($item, (int) $linha->ultimo_item_compra_id);
        $this->assertSame($consumo, (int) $linha->ultimo_consumo_id);
        $this->assertNull($linha->ultima_compra_desfeita_id);
        $this->assertSame('625.00', $this->dois($linha->quantidade_depois));

        $this->expectException(QueryException::class);
        $this->conversao($fazenda, $insumo);
    }

    public function test_a_conversao_e_imutavel(): void
    {
        $fazenda = $this->fazenda();
        $conversao = $this->conversao($fazenda, $this->insumo($fazenda));

        $this->expectException(LogicException::class);
        $conversao->update(['quantidade_depois' => 1]);
    }

    // ---------- LP31: os tipos do desfazer ----------

    public function test_o_desfazer_aceita_os_tres_tipos_novos_so_com_registro_da_mesma_fazenda(): void
    {
        $this->assertContains('sessao_pesagem', Desfazer::TIPOS);
        $this->assertContains('lote_operacao', Desfazer::TIPOS);
        $this->assertContains('conversao_insumo', Desfazer::TIPOS);

        $fazenda = $this->fazenda();
        $outra = $this->fazenda('Fazenda Vista Alegre');
        $sessao = $this->sessao($fazenda);
        $operacao = $this->operacao($fazenda, $this->lote($fazenda, 'A'), $this->lote($fazenda, 'B'));
        $conversao = $this->conversao($fazenda, $this->insumo($fazenda));

        foreach (['sessao_pesagem' => $sessao->id, 'lote_operacao' => $operacao->id, 'conversao_insumo' => $conversao->id] as $tipo => $id) {
            $linha = Desfazer::create([
                'fazenda_id' => $fazenda->id, 'tipo' => $tipo, 'registro_id' => $id, 'ocorrencia' => 1,
                'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => "d-{$tipo}",
            ]);
            $this->assertSame($tipo, $linha->tipo);

            try {
                Desfazer::create([
                    'fazenda_id' => $outra->id, 'tipo' => $tipo, 'registro_id' => $id, 'ocorrencia' => 2,
                    'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => "d2-{$tipo}",
                ]);
                $this->fail("{$tipo}: aceitou o registro de outra fazenda");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertNotNull($sessao->fresh()->desfeita);
        $this->assertNotNull($operacao->fresh()->desfeita);
        $this->assertNotNull($conversao->fresh()->desfeita);
    }

    public function test_o_desfazer_recusa_registro_que_nao_existe_nos_tres_tipos_novos(): void
    {
        $fazenda = $this->fazenda();

        foreach (['sessao_pesagem', 'lote_operacao', 'conversao_insumo'] as $tipo) {
            try {
                Desfazer::create([
                    'fazenda_id' => $fazenda->id, 'tipo' => $tipo, 'registro_id' => 999, 'ocorrencia' => 1,
                    'usuario_id' => $this->usuario()->id, 'chave_idempotencia' => "d-{$tipo}",
                ]);
                $this->fail("{$tipo}: aceitou um registro que não existe");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
