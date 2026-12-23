<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoDominio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.06; LP38): os casos que as lacunas dos testes do estoque acharam, com valores diferentes entre si (R3):
 * as duas referências ao desfazer uma compra com uma conversão no meio, a embalagem de outro tamanho, o item em embalagens num insumo
 * sem embalagem, a embalagem incompleta, a conversão desfeita que fica na lista, o reenvio do Editar e as frases da recusa do desfazer
 * da conversão.
 */
class LacunasDoEstoqueTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    private function linha(string $nome): object
    {
        return DB::table('insumos')->where('fazenda_id', $this->fazenda)->where('nome', $nome)->first();
    }

    private function converter(int $insumo, string $chave, float $quanto = 3)
    {
        return $this->auth()->postJson("/api/insumos/{$insumo}/conversao", [
            'fazenda_id' => $this->fazenda, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => $quanto,
            'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => $chave,
        ]);
    }

    private function editar(int $insumo, array $campos, string $chave)
    {
        return $this->auth()->patchJson("/api/insumos/{$insumo}", array_merge(['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave], $campos));
    }

    private function desfazerCompra(int $compra, string $chave)
    {
        return $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    // ---- as duas referências, com uma conversão no meio (LP22, LP27, LP38) -------------------------

    public function test_desfazer_a_compra_com_conversao_no_meio_devolve_as_referencias_na_unidade_de_agora(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 6, 'valor_unitario' => 100]], '2026-12-01', 'meio-1');
        $verm = $this->linha('Vermífugo Ivermax')->id;
        $antes = $this->comprarOk([['insumo_id' => $verm, 'quantidade' => 4, 'valor_unitario' => 91.50]], '2026-12-02', 'meio-2');
        $this->converter($verm, 'meio-conv')->assertStatus(201);
        $depois = $this->comprarOk([['insumo_id' => $verm, 'quantidade_embalagens' => 5, 'preco_embalagem' => 97.30]], '2026-12-03', 'meio-3');
        $agora = $this->linha('Vermífugo Ivermax');
        $this->assertEquals(45, $agora->quantidade);
        $this->assertEquals(32.43, $agora->valor_referencia);
        $this->assertEquals(97.30, $agora->preco_embalagem_referencia);

        $this->desfazerCompra($depois, 'meio-desfaz-3')->assertStatus(201);

        $volta = $this->linha('Vermífugo Ivermax');
        $this->assertEquals(30, $volta->quantidade);
        $this->assertEquals(30.50, $volta->valor_referencia, '91,50 por frasco, dividido pelo fator 3');
        $this->assertEquals(91.50, $volta->preco_embalagem_referencia, 'round(91,50 x 3 / 3, 2): o preço do frasco da compra de antes');

        $this->desfazerCompra($antes, 'meio-desfaz-2')->assertStatus(201);

        $fim = $this->linha('Vermífugo Ivermax');
        $this->assertEquals(18, $fim->quantidade, '(6 + 4 frascos - 4 frascos) x 3 doses');
        $this->assertEquals(33.33, $fim->valor_referencia);
        $this->assertEquals(100.00, $fim->preco_embalagem_referencia);
    }

    public function test_a_embalagem_de_outro_tamanho_deixa_o_preco_da_embalagem_nulo_no_desfazer(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose', 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'quantidade_por_embalagem' => 3], 'quantidade_embalagens' => 2, 'preco_embalagem' => 90]], '2026-12-01', 'tam-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $this->editar($vacina, ['quantidade_por_embalagem' => 5], 'tam-editar')->assertOk();
        $segunda = $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 2, 'preco_embalagem' => 120]], '2026-12-02', 'tam-2');
        $this->assertEquals(16, $this->linha('Vacina contra aftosa')->quantidade);

        $this->desfazerCompra($segunda, 'tam-desfaz')->assertStatus(201);

        $volta = $this->linha('Vacina contra aftosa');
        $this->assertEquals(6, $volta->quantidade);
        $this->assertEquals(30.00, $volta->valor_referencia);
        $this->assertNull($volta->preco_embalagem_referencia, 'a compra que ficou veio em frascos de 3, e o frasco de agora tem 5');
    }

    // ---- o cadastro que mudou e a embalagem incompleta (LP20, LP24, LP38) --------------------------

    public function test_o_item_em_embalagens_num_insumo_sem_embalagem_diz_que_o_cadastro_mudou(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 130, 'valor_unitario' => 4.35]], '2026-12-01', 'sem-emb-1');
        $mineral = $this->linha('Mineral')->id;
        $antes = $this->contagens();

        $this->comprar([['insumo_id' => $mineral, 'quantidade_embalagens' => 3, 'preco_embalagem' => 110.40]], '2026-12-02', 'sem-emb-2')
            ->assertStatus(422)->assertJsonPath('mensagem', 'O cadastro de Mineral mudou. Confira a quantidade.');
        $this->comprar([['insumo_id' => $mineral, 'quantidade_embalagens' => 3, 'preco_embalagem' => 110.40, 'quantidade_por_embalagem' => 25]], '2026-12-02', 'sem-emb-3')
            ->assertStatus(422)->assertJsonPath('mensagem', 'O cadastro de Mineral mudou. Confira a quantidade.');

        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(130, $this->linha('Mineral')->quantidade);
    }

    public function test_a_embalagem_incompleta_e_recusada_na_compra_e_no_editar(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 130, 'valor_unitario' => 4.35]], '2026-12-01', 'inc-1');
        $mineral = $this->linha('Mineral')->id;
        $antes = $this->contagens();
        $frase = 'Informe o nome da embalagem, o plural e quanto vem em cada uma.';

        $semQuanto = ['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'saco', 'embalagem' => 'saco', 'embalagem_plural' => 'sacos'], 'quantidade' => 9, 'valor_unitario' => 23.90];
        $this->comprar([$semQuanto], '2026-12-02', 'inc-2')->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $semNome = ['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'saco', 'quantidade_por_embalagem' => 25], 'quantidade' => 9, 'valor_unitario' => 23.90];
        $this->comprar([$semNome], '2026-12-02', 'inc-3')->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->editar($mineral, ['quantidade_por_embalagem' => 25], 'inc-4')->assertStatus(422)->assertJsonPath('mensagem', $frase);
        $this->editar($mineral, ['embalagem' => 'saco', 'embalagem_plural' => 'sacos'], 'inc-5')->assertStatus(422)->assertJsonPath('mensagem', $frase);

        $this->assertSame($antes, $this->contagens());
        $this->assertNull($this->linha('Mineral')->embalagem);
    }

    public function test_o_editar_tira_a_embalagem_mandando_os_tres_campos_nulos(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm', 'embalagem' => 'bola', 'embalagem_plural' => 'bolas', 'quantidade_por_embalagem' => 1000], 'quantidade_embalagens' => 4, 'preco_embalagem' => 620]], '2026-12-01', 'tira-1');
        $arame = $this->linha('Arame ovalado 16x14')->id;

        $this->editar($arame, ['embalagem' => null, 'embalagem_plural' => null, 'quantidade_por_embalagem' => null], 'tira-2')->assertOk();

        $linha = $this->linha('Arame ovalado 16x14');
        $this->assertNull($linha->embalagem);
        $this->assertNull($linha->embalagem_plural);
        $this->assertNull($linha->quantidade_por_embalagem);
        $this->assertNull($linha->preco_embalagem_referencia, 'sem embalagem não há preço dela');
        $this->assertEquals(4000, $linha->quantidade);
    }

    // ---- o reenvio do Editar (LP38) ----------------------------------------------------------------

    public function test_o_reenvio_do_editar_nao_corrige_de_novo_e_a_chave_de_outro_insumo_e_recusada(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm', 'embalagem' => 'bola', 'embalagem_plural' => 'bolas', 'quantidade_por_embalagem' => 1000], 'quantidade_embalagens' => 4, 'preco_embalagem' => 620],
            ['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 130, 'valor_unitario' => 4.35],
        ], '2026-12-01', 'reenvio-1');
        $arame = $this->linha('Arame ovalado 16x14')->id;
        $mineral = $this->linha('Mineral')->id;

        $primeiro = $this->editar($arame, ['embalagem' => 'rolo', 'embalagem_plural' => 'rolos'], 'reenvio-editar')->assertOk();
        $primeiro->assertJsonPath('reenvio_detectado', false);
        $reenvio = $this->editar($arame, ['embalagem' => 'rolo', 'embalagem_plural' => 'rolos'], 'reenvio-editar')->assertOk();

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_cadastro_corrigido')->count());
        $this->editar($mineral, ['unidade' => 'kg'], 'reenvio-editar')->assertStatus(422);
        $this->assertSame('rolo', $this->linha('Arame ovalado 16x14')->embalagem);
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_cadastro_corrigido')->count());
    }

    // ---- a conversão desfeita na lista (LP30, LP38) ------------------------------------------------

    public function test_a_conversao_desfeita_fica_na_lista_marcada_e_sem_somar(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 9, 'valor_unitario' => 100]], '2026-12-01', 'lista-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $conversao = (int) $this->converter($vacina, 'lista-conv', 40)->assertStatus(201)->json('conversao.id');
        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'lista-desfaz'])->assertStatus(201);

        $leitura = $this->auth()->getJson("/api/insumos/{$vacina}?fazenda_id={$this->fazenda}")->assertOk()->json();

        $mudanca = collect($leitura['movimentos'])->where('tipo', 'conversao')->sole();
        $this->assertSame($conversao, $mudanca['conversao_id']);
        $this->assertSame('Marta', $mudanca['desfeito']['por']);
        $this->assertNotNull($mudanca['desfeito']['em']);
        $this->assertSame('frasco', $mudanca['antes']['unidade']);
        $this->assertEquals(9, $mudanca['antes']['quantidade']);
        $this->assertSame('dose', $mudanca['depois']['unidade']);
        $this->assertEquals(360, $mudanca['depois']['quantidade']);
        $this->assertEquals(9, $leitura['soma_dos_movimentos'], 'a conversão não soma');
        $this->assertNull($leitura['insumo']['conversao_id']);
    }

    // ---- as frases da recusa do desfazer da conversão (LP28, LP38) ---------------------------------

    public function test_a_recusa_diz_o_uso_desfeito_e_a_vacina_desfeita_com_o_substantivo_de_cada_fato(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 20, 'valor_unitario' => 100]], '2026-12-01', 'frase-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $uso = (int) $this->auth()->postJson("/api/insumos/{$vacina}/usos", ['fazenda_id' => $this->fazenda, 'data' => '2026-12-02', 'quantidade' => 3, 'unidade' => 'frasco', 'chave_idempotencia' => 'frase-uso'])->assertStatus(201)->json('consumo.id');
        $evento = (int) $this->usarNaSaude($vacina, 4, 'frase-saude', 2, '2026-12-03 08:00:00')->assertStatus(201)->json('evento.id');
        $conversao = (int) $this->converter($vacina, 'frase-conv', 50)->assertStatus(201)->json('conversao.id');
        $desfazer = fn () => $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase-desfaz-'.uniqid()]);

        $this->auth()->postJson("/api/insumos/usos/{$uso}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase-uso-desfaz'])->assertStatus(201);
        $desfazer()->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, o uso de 02/12/2026 foi desfeito, e o estoque já mudou na unidade nova.');

        $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase-saude-desfaz'])->assertStatus(201);
        $desfazer()->assertStatus(422)->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, o uso de 02/12/2026 foi desfeito, e o estoque já mudou na unidade nova.');
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
        $this->assertEquals(1000, $this->linha('Vacina contra aftosa')->quantidade, '20 frascos x 50 doses: o uso e a vacina voltaram, e a recusa não mexeu');
    }

    public function test_a_recusa_diz_a_vacina_desfeita_quando_so_ela_foi_desfeita(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 20, 'valor_unitario' => 100]], '2026-12-01', 'frase2-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $evento = (int) $this->usarNaSaude($vacina, 4, 'frase2-saude', 2, '2026-12-03 08:00:00')->assertStatus(201)->json('evento.id');
        $conversao = (int) $this->converter($vacina, 'frase2-conv', 30)->assertStatus(201)->json('conversao.id');
        $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase2-saude-desfaz'])->assertStatus(201);

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase2-desfaz'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, a vacina de 03/12/2026 foi desfeita, e o estoque já mudou na unidade nova.');
        $this->assertEquals(600, $this->linha('Vacina contra aftosa')->quantidade);
    }

    public function test_a_recusa_diz_a_compra_que_houve_depois_da_mudanca(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 20, 'valor_unitario' => 100]], '2026-12-01', 'frase3-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $conversao = (int) $this->converter($vacina, 'frase3-conv', 30)->assertStatus(201)->json('conversao.id');
        $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 2, 'preco_embalagem' => 88.80]], '2026-12-06', 'frase3-2');

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'frase3-desfaz'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, houve a compra de 06/12/2026. Desfaça essa compra antes.');
    }

    // ---- o desfazer de antes da conversão, no mesmo segundo (LP26) ---------------------------------

    public function test_um_uso_desfeito_antes_da_conversao_no_mesmo_segundo_nao_segura_o_desfazer_dela(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 100]], '2026-12-01', 'seg-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $uso = (int) $this->auth()->postJson("/api/insumos/{$vacina}/usos", ['fazenda_id' => $this->fazenda, 'data' => '2026-12-02', 'quantidade' => 2, 'unidade' => 'frasco', 'chave_idempotencia' => 'seg-uso'])->assertStatus(201)->json('consumo.id');
        $this->auth()->postJson("/api/insumos/usos/{$uso}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'seg-uso-desfaz'])->assertStatus(201);
        $conversao = (int) $this->converter($vacina, 'seg-conv', 45)->assertStatus(201)->json('conversao.id');

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'seg-desfaz'])->assertStatus(201);

        $this->assertSame('frasco', $this->linha('Vacina contra aftosa')->unidade);
        $this->assertEquals(12, $this->linha('Vacina contra aftosa')->quantidade);
        Carbon::setTestNow();
    }

    // ---- o Editar da unidade depois de uma conversão (QP5, LP30) -----------------------------------

    public function test_o_editar_da_unidade_depois_da_conversao_mantem_os_de_antes_e_o_desfazer_volta_a_frasco(): void
    {
        // A compra é de 09/12: o hoje do teste vai para lá (a compra não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 8, 'valor_unitario' => 100]], '2026-12-01', 'ed-u-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $conversao = (int) $this->converter($vacina, 'ed-u-conv', 25)->assertStatus(201)->json('conversao.id');
        $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 2, 'preco_embalagem' => 61.40]], '2026-12-09', 'ed-u-2');
        $this->editar($vacina, ['unidade' => 'ml'], 'ed-u-editar')->assertOk();

        $leitura = $this->auth()->getJson("/api/insumos/{$vacina}?fazenda_id={$this->fazenda}")->assertOk()->json();

        $movimentos = collect($leitura['movimentos']);
        $compras = $movimentos->where('tipo', 'compra')->keyBy('data');
        $this->assertSame('frasco', $compras['2026-12-01']['unidade']);
        $this->assertSame('ml', $compras['2026-12-09']['unidade']);
        $mudanca = $movimentos->where('tipo', 'conversao')->sole();
        $this->assertSame('frasco', $mudanca['antes']['unidade']);
        $this->assertSame('ml', $mudanca['depois']['unidade']);
        $this->assertEquals(250, $leitura['soma_dos_movimentos'], '8 x 25 + 2 x 25');

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'ed-u-desfaz'])->assertStatus(422);
    }

    public function test_o_editar_da_unidade_logo_depois_da_conversao_e_o_desfazer_volta_a_frasco_com_a_quantidade_dividida(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 8, 'valor_unitario' => 100]], '2026-12-01', 'ed-v-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $conversao = (int) $this->converter($vacina, 'ed-v-conv', 25)->assertStatus(201)->json('conversao.id');
        $this->editar($vacina, ['unidade' => 'ml'], 'ed-v-editar')->assertOk();

        $leitura = $this->auth()->getJson("/api/insumos/{$vacina}?fazenda_id={$this->fazenda}")->assertOk()->json();
        $this->assertSame('frasco', collect($leitura['movimentos'])->where('tipo', 'compra')->sole()['unidade']);
        $this->assertSame('ml', collect($leitura['movimentos'])->where('tipo', 'conversao')->sole()['depois']['unidade']);

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'ed-v-desfaz'])->assertStatus(201);

        $volta = $this->linha('Vacina contra aftosa');
        $this->assertSame('frasco', $volta->unidade);
        $this->assertEquals(8, $volta->quantidade);
    }
}
