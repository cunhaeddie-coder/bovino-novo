<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.02; LP20 a LP23, LP30, DE17): o insumo que vem em embalagem (frasco de 3 doses, bola de 1.000 m),
 * a compra em embalagens e o Editar. Escritos antes do código: hoje falham porque o item não aceita `quantidade_embalagens`
 * e `PATCH /api/insumos/{insumo}` não existe.
 *
 * Contrato fixado aqui (a E4-A4.06 e a E4-A4.07 seguem):
 * - o insumo novo manda `insumo_novo.embalagem`, `.embalagem_plural` e `.quantidade_por_embalagem`;
 * - o item em embalagem manda só `quantidade_embalagens` e `preco_embalagem` (sem `quantidade` e sem `valor_unitario`);
 * - o item de um insumo que já existe pode mandar `quantidade_por_embalagem`, o número que a tela mostrou (LP24);
 * - o Editar é `PATCH /api/insumos/{insumo}` com `fazenda_id`, `chave_idempotencia` e só os campos que mudam
 *   (`unidade`, `embalagem`, `embalagem_plural`, `quantidade_por_embalagem`); responde 200 com `insumo`;
 * - o evento `insumo_cadastro_corrigido` traz, no payload, `insumo_id` e `antes` e `depois` só com os campos que mudaram;
 * - a leitura do estoque traz `insumo.conversao_id` (nulo sem conversão que se desfaça) e `unidade` em cada movimento.
 *
 * Valores diferentes em tudo (R3), com o caso que não divide redondo: R$ 100,00 por frasco de 3 doses (R$ 33,33 a dose).
 */
class InsumoEmEmbalagemTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    /** @return array<string, mixed> */
    private function frasco(int $embalagens = 7, float $preco = 100.00): array
    {
        return [
            'insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose', 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'quantidade_por_embalagem' => 3],
            'quantidade_embalagens' => $embalagens, 'preco_embalagem' => $preco,
        ];
    }

    /** @return array<string, mixed> */
    private function bola(int $embalagens = 4, float $preco = 620.00): array
    {
        return [
            'insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm', 'embalagem' => 'bola', 'embalagem_plural' => 'bolas', 'quantidade_por_embalagem' => 1000],
            'quantidade_embalagens' => $embalagens, 'preco_embalagem' => $preco,
        ];
    }

    private function editar(int $insumo, array $campos, string $chave = 'editar-1', ?int $fazenda = null)
    {
        return $this->auth()->patchJson("/api/insumos/{$insumo}", array_merge(['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave], $campos));
    }

    private function linhaDe(string $nome): object
    {
        return DB::table('insumos')->where('fazenda_id', $this->fazenda)->where('nome', $nome)->first();
    }

    private function desfazerCompra(int $compra, string $chave): void
    {
        $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave])->assertStatus(201);
    }

    // ---- a compra em embalagens ------------------------------------------------------------------

    public function test_a_compra_em_embalagens_poe_no_estoque_o_de_dentro_e_o_total_sai_exato(): void
    {
        $resposta = $this->comprar([
            $this->frasco(7, 100.00),
            $this->bola(4, 620.00),
            ['insumo_novo' => ['nome' => 'Sal proteinado', 'unidade' => 'saco'], 'quantidade' => 25, 'valor_unitario' => 88.40],
        ], '2026-12-05', 'emb-1');

        $resposta->assertStatus(201);
        $compra = DB::table('compras_insumo')->sole();
        $this->assertEquals(5390.00, $compra->valor_total, '7 x 100,00 + 4 x 620,00 + 25 x 88,40, exato (a dose a R$ 33,33 daria 699,93)');
        $this->assertEquals(5390.00, DB::table('obrigacoes_financeiras')->where('compra_insumo_id', $compra->id)->value('valor'));

        $vacina = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(21, $vacina->quantidade);
        $this->assertSame('dose', $vacina->unidade);
        $this->assertSame('frasco', $vacina->embalagem);
        $this->assertSame('frascos', $vacina->embalagem_plural);
        $this->assertEquals(3, $vacina->quantidade_por_embalagem);
        $this->assertEquals(33.33, $vacina->valor_referencia, 'por dose, só informativo');
        $this->assertEquals(100.00, $vacina->preco_embalagem_referencia);
        $item = DB::table('compra_insumo_itens')->where('insumo_id', $vacina->id)->sole();
        $this->assertEquals(21, $item->quantidade);
        $this->assertSame(7, (int) $item->quantidade_embalagens);
        $this->assertEquals(100.00, $item->preco_embalagem);
        $this->assertEquals(33.33, $item->valor_unitario);

        $arame = $this->linhaDe('Arame ovalado 16x14');
        $this->assertEquals(4000, $arame->quantidade);
        $this->assertEquals(0.62, $arame->valor_referencia);
        $this->assertEquals(620.00, $arame->preco_embalagem_referencia);
        $this->assertSame('bolas', $arame->embalagem_plural);

        $sal = $this->linhaDe('Sal proteinado');
        $this->assertEquals(25, $sal->quantidade);
        $this->assertNull($sal->embalagem);
        $this->assertNull($sal->preco_embalagem_referencia);
        $this->assertNull(DB::table('compra_insumo_itens')->where('insumo_id', $sal->id)->value('quantidade_embalagens'));

        $estoque = collect($resposta->json('estoque'))->keyBy('nome');
        $this->assertEquals(21, $estoque['Vacina contra aftosa']['entrou']);
        $this->assertEquals(4000, $estoque['Arame ovalado 16x14']['entrou']);
    }

    public function test_as_recusas_da_compra_em_embalagens_nao_deixam_efeito_e_usam_o_nome_da_embalagem(): void
    {
        $this->comprar([$this->bola(4, 620.00)], '2026-12-05', 'emb-r1')->assertStatus(201);
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;
        $antes = $this->contagens();

        $inexato = $this->bola();
        $inexato['quantidade_embalagens'] = 2.5;
        $this->comprar([$inexato], '2026-12-06', 'emb-r2')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A quantidade de bolas tem de ser um número inteiro.');
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 2.5, 'preco_embalagem' => 620]], '2026-12-06', 'emb-r2b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'A quantidade de bolas tem de ser um número inteiro.');
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 0, 'preco_embalagem' => 620]], '2026-12-06', 'emb-r3')->assertStatus(422);
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 3, 'preco_embalagem' => 0]], '2026-12-06', 'emb-r4')->assertStatus(422);
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 3, 'preco_embalagem' => -12.5]], '2026-12-06', 'emb-r5')->assertStatus(422);

        $semQuanto = $this->frasco();
        $semQuanto['insumo_novo']['quantidade_por_embalagem'] = 0;
        $this->comprar([$semQuanto], '2026-12-06', 'emb-r6')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Quanto vem em cada frasco tem de ser maior que zero.');
        $quaseZero = $this->frasco();
        $quaseZero['insumo_novo']['quantidade_por_embalagem'] = 0.004;
        $this->comprar([$quaseZero], '2026-12-06', 'emb-r6b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Quanto vem em cada frasco tem de ser maior que zero.');
        $negativo = $this->frasco();
        $negativo['insumo_novo']['quantidade_por_embalagem'] = -3;
        $this->comprar([$negativo], '2026-12-06', 'emb-r7')->assertStatus(422);

        $this->assertSame($antes, $this->contagens());
    }

    public function test_o_preco_da_embalagem_zero_ou_negativo_e_recusado_com_o_nome_dela(): void
    {
        $this->comprar([$this->bola(4, 620.00)], '2026-12-05', 'emb-p1')->assertStatus(201);
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;
        $antes = $this->contagens();

        foreach ([0, -12.5] as $i => $preco) {
            $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 3, 'preco_embalagem' => $preco]], '2026-12-06', "emb-p2-{$i}")
                ->assertStatus(422)->assertJsonPath('mensagem', 'O preço de cada bola tem de ser maior que zero.');
        }

        $this->assertSame($antes, $this->contagens());
    }

    public function test_o_item_de_um_insumo_que_ja_existe_em_embalagem_confere_o_quanto_vem_que_a_tela_mostrou(): void
    {
        $this->comprarOk([$this->bola(4, 620.00)], '2026-12-05', 'emb-e1');
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;
        $antes = $this->contagens();

        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 3, 'preco_embalagem' => 650, 'quantidade_por_embalagem' => 500]], '2026-12-06', 'emb-e2')
            ->assertStatus(422)->assertJsonPath('mensagem', 'O cadastro de Arame ovalado 16x14 mudou. Confira a quantidade.');
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(4000, $this->linhaDe('Arame ovalado 16x14')->quantidade);

        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 3, 'preco_embalagem' => 650, 'quantidade_por_embalagem' => 1000]], '2026-12-06', 'emb-e3')->assertStatus(201);
        $linha = $this->linhaDe('Arame ovalado 16x14');
        $this->assertEquals(7000, $linha->quantidade);
        $this->assertEquals(0.65, $linha->valor_referencia);
        $this->assertEquals(650.00, $linha->preco_embalagem_referencia);
        $this->assertEquals(1950.00, DB::table('compras_insumo')->orderByDesc('id')->value('valor_total'), '3 x 650,00');

        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 1, 'preco_embalagem' => 640]], '2026-12-07', 'emb-e4')->assertStatus(201);
        $this->assertEquals(8000, $this->linhaDe('Arame ovalado 16x14')->quantidade, 'o site velho não manda o quanto vem: vale o cadastro');

        // O preço com 3 casas: o total usa o mesmo preço arredondado que o item grava (7 x 100,01), e não 7 x 100,006 = 700,04.
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 7, 'preco_embalagem' => 100.006]], '2026-12-07', 'emb-e5')->assertStatus(201);
        $this->assertEquals(700.07, DB::table('compras_insumo')->orderByDesc('id')->value('valor_total'));
        $this->assertEquals(100.01, DB::table('compra_insumo_itens')->orderByDesc('id')->value('preco_embalagem'));
        $this->comprar([['insumo_id' => $arame, 'quantidade_embalagens' => 2, 'preco_embalagem' => 0.004]], '2026-12-07', 'emb-e6')
            ->assertStatus(422)->assertJsonPath('mensagem', 'O preço de cada bola tem de ser maior que zero.');
    }

    public function test_o_item_comprado_solto_apaga_o_preco_da_embalagem_de_referencia(): void
    {
        $this->comprarOk([$this->frasco(7, 100.00)], '2026-12-05', 'solto-1');
        $vacina = $this->linhaDe('Vacina contra aftosa')->id;
        $this->assertEquals(100.00, $this->linhaDe('Vacina contra aftosa')->preco_embalagem_referencia);

        $this->comprarOk([['insumo_id' => $vacina, 'quantidade' => 50, 'valor_unitario' => 31.17]], '2026-12-06', 'solto-2');

        $depois = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(71, $depois->quantidade);
        $this->assertEquals(31.17, $depois->valor_referencia);
        $this->assertNull($depois->preco_embalagem_referencia);
    }

    // ---- o desfazer da compra devolve as duas referências ----------------------------------------

    public function test_desfazer_a_compra_em_embalagens_volta_as_duas_referencias_da_compra_mais_recente_que_ficou(): void
    {
        $primeira = $this->comprarOk([$this->frasco(7, 100.00)], '2026-12-01', 'ref-1');
        $vacina = $this->linhaDe('Vacina contra aftosa')->id;
        $segunda = $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 5, 'preco_embalagem' => 91.50]], '2026-12-02', 'ref-2');
        $this->assertEquals(36, $this->linhaDe('Vacina contra aftosa')->quantidade);
        $this->assertEquals(30.50, $this->linhaDe('Vacina contra aftosa')->valor_referencia);

        $this->desfazerCompra($segunda, 'ref-desfaz-2');

        $volta = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(21, $volta->quantidade);
        $this->assertEquals(33.33, $volta->valor_referencia);
        $this->assertEquals(100.00, $volta->preco_embalagem_referencia);

        $this->desfazerCompra($primeira, 'ref-desfaz-1');

        $zero = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(0, $zero->quantidade);
        $this->assertEquals(0, $zero->valor_referencia);
        $this->assertNull($zero->preco_embalagem_referencia);
    }

    public function test_desfazer_a_compra_mais_nova_que_foi_solta_devolve_o_preco_da_embalagem_da_anterior(): void
    {
        $this->comprarOk([$this->frasco(7, 100.00)], '2026-12-01', 'solta-1');
        $vacina = $this->linhaDe('Vacina contra aftosa')->id;
        $solta = $this->comprarOk([['insumo_id' => $vacina, 'quantidade' => 50, 'valor_unitario' => 31.17]], '2026-12-02', 'solta-2');
        $this->assertNull($this->linhaDe('Vacina contra aftosa')->preco_embalagem_referencia);

        $this->desfazerCompra($solta, 'solta-desfaz');

        $volta = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(21, $volta->quantidade);
        $this->assertEquals(33.33, $volta->valor_referencia);
        $this->assertEquals(100.00, $volta->preco_embalagem_referencia);
    }

    public function test_desfazer_a_compra_em_embalagens_que_ficou_por_cima_de_uma_solta_zera_o_preco_da_embalagem(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose', 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'quantidade_por_embalagem' => 3], 'quantidade_embalagens' => 2, 'preco_embalagem' => 90]], '2026-12-01', 'base-1');
        $vacina = $this->linhaDe('Vacina contra aftosa')->id;
        $this->comprarOk([['insumo_id' => $vacina, 'quantidade' => 50, 'valor_unitario' => 31.17]], '2026-12-02', 'base-2');
        $emEmbalagem = $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 5, 'preco_embalagem' => 100]], '2026-12-03', 'base-3');

        $this->desfazerCompra($emEmbalagem, 'base-desfaz');

        $volta = $this->linhaDe('Vacina contra aftosa');
        $this->assertEquals(56, $volta->quantidade);
        $this->assertEquals(31.17, $volta->valor_referencia);
        $this->assertNull($volta->preco_embalagem_referencia, 'a compra que ficou por cima foi solta');
    }

    // ---- o Editar --------------------------------------------------------------------------------

    public function test_editar_muda_o_nome_o_plural_e_o_quanto_vem_sem_mexer_no_estoque_e_vira_evento(): void
    {
        $this->comprarOk([$this->bola(4, 620.00)], '2026-12-05', 'ed-1');
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;

        $r = $this->editar($arame, ['embalagem' => 'rolo', 'embalagem_plural' => 'rolos', 'quantidade_por_embalagem' => 500])->assertOk();

        $r->assertJsonPath('insumo.embalagem', 'rolo');
        $r->assertJsonPath('insumo.embalagem_plural', 'rolos');
        $linha = $this->linhaDe('Arame ovalado 16x14');
        $this->assertSame('rolo', $linha->embalagem);
        $this->assertSame('rolos', $linha->embalagem_plural);
        $this->assertEquals(500, $linha->quantidade_por_embalagem);
        $this->assertEquals(4000, $linha->quantidade, 'o número do estoque não muda');
        $this->assertSame('Arame ovalado 16x14', $linha->nome);
        $this->assertNull($linha->preco_embalagem_referencia, 'mudar o quanto vem apaga o preço da embalagem, que deixou de valer');
        $this->assertEquals(0.62, $linha->valor_referencia);

        $evento = EventoDominio::where('tipo', 'insumo_cadastro_corrigido')->sole();
        $this->assertSame($this->fazenda, (int) $evento->fazenda_id);
        $this->assertSame($arame, $evento->payload['insumo_id']);
        $this->assertSame('bola', $evento->payload['antes']['embalagem']);
        $this->assertSame('rolo', $evento->payload['depois']['embalagem']);
        $this->assertEquals(1000, $evento->payload['antes']['quantidade_por_embalagem']);
        $this->assertEquals(500, $evento->payload['depois']['quantidade_por_embalagem']);
        $this->assertSame(0, DB::table('desfazeres')->count(), 'correção de cadastro não tem desfazer');
    }

    public function test_editar_o_nome_da_embalagem_sem_mudar_o_quanto_vem_mantem_o_preco_da_embalagem(): void
    {
        $this->comprarOk([$this->bola(4, 620.00)], '2026-12-05', 'ed-2');
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;

        $this->editar($arame, ['embalagem' => 'rolo', 'embalagem_plural' => 'rolos'])->assertOk();

        $this->assertEquals(620.00, $this->linhaDe('Arame ovalado 16x14')->preco_embalagem_referencia);
    }

    public function test_editar_pode_passar_um_insumo_solto_a_vir_em_embalagem(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 130, 'valor_unitario' => 4.35]], '2026-12-05', 'ed-3');
        $mineral = $this->linhaDe('Mineral')->id;

        $this->editar($mineral, ['embalagem' => 'saco', 'embalagem_plural' => 'sacos', 'quantidade_por_embalagem' => 25])->assertOk();

        $linha = $this->linhaDe('Mineral');
        $this->assertSame('saco', $linha->embalagem);
        $this->assertEquals(25, $linha->quantidade_por_embalagem);
        $this->assertEquals(130, $linha->quantidade);
        $this->assertNull($linha->preco_embalagem_referencia);
    }

    public function test_as_recusas_do_editar_nao_mudam_nada(): void
    {
        $this->comprarOk([$this->bola(4, 620.00)], '2026-12-05', 'ed-4');
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $antes = (array) $this->linhaDe('Arame ovalado 16x14');
        $eventos = DB::table('eventos_dominio')->count();

        $this->editar($arame, ['quantidade_por_embalagem' => 0], 'ed-r1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Quanto vem em cada bola tem de ser maior que zero.');
        $this->editar($arame, ['quantidade_por_embalagem' => -5], 'ed-r2')->assertStatus(422);
        $this->editar($arame, ['embalagem' => str_repeat('a', 31), 'embalagem_plural' => 'bolas'], 'ed-r3')->assertStatus(422);
        $this->editar($arame, ['embalagem_plural' => str_repeat('a', 31)], 'ed-r4')->assertStatus(422);
        $this->editar($arame, ['unidade' => 'tonelada'], 'ed-r5')->assertStatus(422);
        $this->editar($arame, ['embalagem' => 'rolo'], 'ed-r6', $vizinha)->assertStatus(422);
        $this->editar(999999, ['embalagem' => 'rolo'], 'ed-r7')->assertStatus(422);

        $this->assertEquals($antes, (array) $this->linhaDe('Arame ovalado 16x14'));
        $this->assertSame($eventos, DB::table('eventos_dominio')->count());
    }

    public function test_editar_nao_muda_o_nome_do_insumo(): void
    {
        $this->comprarOk([$this->bola(4, 620.00)], '2026-12-05', 'ed-5');
        $arame = $this->linhaDe('Arame ovalado 16x14')->id;

        $this->editar($arame, ['nome' => 'Outro nome', 'embalagem' => 'rolo', 'embalagem_plural' => 'rolos'])->assertOk();

        $this->assertSame('Arame ovalado 16x14', $this->linhaDe('Arame ovalado 16x14')->nome);
    }

    // ---- a leitura -------------------------------------------------------------------------------

    public function test_a_lista_e_o_estoque_do_insumo_trazem_os_campos_da_embalagem(): void
    {
        $this->comprarOk([$this->frasco(7, 100.00), ['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'saco'], 'quantidade' => 9, 'valor_unitario' => 23.9]], '2026-12-05', 'leit-1');

        $lista = collect($this->auth()->getJson("/api/insumos?fazenda_id={$this->fazenda}")->assertOk()->json('insumos'))->keyBy('nome');
        $this->assertSame('frasco', $lista['Vacina contra aftosa']['embalagem']);
        $this->assertSame('frascos', $lista['Vacina contra aftosa']['embalagem_plural']);
        $this->assertEquals(3, $lista['Vacina contra aftosa']['quantidade_por_embalagem']);
        $this->assertEquals(100.00, $lista['Vacina contra aftosa']['preco_embalagem_referencia']);
        $this->assertNull($lista['Cal']['embalagem']);
        $this->assertNull($lista['Cal']['quantidade_por_embalagem']);
        $this->assertNull($lista['Cal']['preco_embalagem_referencia']);

        $id = $lista['Vacina contra aftosa']['id'];
        $estoque = $this->auth()->getJson("/api/insumos/{$id}?fazenda_id={$this->fazenda}")->assertOk();
        $estoque->assertJsonPath('insumo.embalagem', 'frasco');
        $estoque->assertJsonPath('insumo.embalagem_plural', 'frascos');
        $this->assertEquals(3, $estoque->json('insumo.quantidade_por_embalagem'));
        $this->assertEquals(100.00, $estoque->json('insumo.preco_embalagem_referencia'));
        $estoque->assertJsonPath('insumo.conversao_id', null);
        $estoque->assertJsonPath('movimentos.0.tipo', 'compra');
        $estoque->assertJsonPath('movimentos.0.unidade', 'dose');
        $this->assertEquals(21, $estoque->json('movimentos.0.quantidade'));
        $this->assertEquals(21, $estoque->json('soma_dos_movimentos'));
    }
}
