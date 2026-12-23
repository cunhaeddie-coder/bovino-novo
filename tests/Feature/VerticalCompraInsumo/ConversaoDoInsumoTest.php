<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (E4-A4.02; LP25 a LP28, LP30, QP4 = A, DE17): "passar a contar pela unidade de dentro" (12 frascos viram 600
 * doses), o desfazer da conversão e o que a conversão muda nos desfazeres e na leitura de antes dela. Escritos antes do código:
 * hoje falham porque `POST /api/insumos/{insumo}/conversao` e `POST /api/insumos/conversoes/{conversao}/desfazer` não existem.
 *
 * Contrato fixado aqui (a E4-A4.06 e a E4-A4.07 seguem):
 * - a conversão manda `fazenda_id`, `unidade_nova`, `quantidade_por_embalagem`, `embalagem`, `embalagem_plural` e
 *   `chave_idempotencia`; responde 201 (200 e `reenvio_detectado: true` no reenvio) com `conversao: {id}` e `insumo` (o de agora);
 * - o desfazer manda `fazenda_id` e `chave_idempotencia` e responde 201/200 com `conversao.id` e `insumo`;
 * - a leitura do estoque traz o movimento `conversao` com `conversao_id`, `antes` e `depois` (cada um `{quantidade, unidade}`),
 *   que não soma; cada movimento de compra e de uso traz a `unidade` em que se mostra (a de antes ou a de agora).
 *
 * Valores diferentes em tudo (R3), com o que não divide redondo: R$ 100,00 por frasco de 3 doses.
 */
class ConversaoDoInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    private function converter(int $insumo, array $campos, string $chave, ?int $fazenda = null)
    {
        return $this->auth()->postJson("/api/insumos/{$insumo}/conversao", array_merge([
            'fazenda_id' => $fazenda ?? $this->fazenda, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 50,
            'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => $chave,
        ], $campos));
    }

    private function desfazerConversao(int $conversao, string $chave, ?int $fazenda = null)
    {
        return $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    private function usar(int $insumo, float $quantidade, string $unidade, string $chave, string $data = '2026-12-04')
    {
        return $this->auth()->postJson("/api/insumos/{$insumo}/usos", [
            'fazenda_id' => $this->fazenda, 'data' => $data, 'quantidade' => $quantidade, 'unidade' => $unidade, 'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerUso(int $consumo, string $chave)
    {
        return $this->auth()->postJson("/api/insumos/usos/{$consumo}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    private function desfazerCompra(int $compra, string $chave)
    {
        return $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave]);
    }

    private function linha(string $nome): object
    {
        return DB::table('insumos')->where('fazenda_id', $this->fazenda)->where('nome', $nome)->first();
    }

    /** @return array<string, mixed> */
    private function estoque(int $insumo): array
    {
        return $this->auth()->getJson("/api/insumos/{$insumo}?fazenda_id={$this->fazenda}")->assertOk()->json();
    }

    /** A vacina contra aftosa: 6 frascos a R$ 100,00 (01/12) e 4 a R$ 91,50 (02/12), 10 frascos. @return array{0: int, 1: int, 2: int} insumo, compra 1, compra 2 */
    private function vacinaEmFrascos(): array
    {
        $primeira = $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 6, 'valor_unitario' => 100]], '2026-12-01', 'vac-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $segunda = $this->comprarOk([['insumo_id' => $vacina, 'quantidade' => 4, 'valor_unitario' => 91.50]], '2026-12-02', 'vac-2');

        return [$vacina, $primeira, $segunda];
    }

    // ---- converter -------------------------------------------------------------------------------

    public function test_converter_frascos_em_doses_multiplica_o_estoque_e_divide_o_valor_de_referencia(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 7, 'valor_unitario' => 100]], '2026-12-03', 'verm-1');
        $verm = $this->linha('Vermífugo Ivermax')->id;
        $item = (int) DB::table('compra_insumo_itens')->where('insumo_id', $verm)->value('id');

        $r = $this->converter($verm, ['quantidade_por_embalagem' => 3], 'conv-1')->assertStatus(201);

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('insumo.unidade', 'dose');
        $linha = $this->linha('Vermífugo Ivermax');
        $this->assertSame('dose', $linha->unidade);
        $this->assertEquals(21, $linha->quantidade);
        $this->assertEquals(33.33, $linha->valor_referencia, '100,00 / 3, arredondado, só informativo');
        $this->assertEquals(100.00, $linha->preco_embalagem_referencia, 'o valor de referência de antes');
        $this->assertSame('frasco', $linha->embalagem);
        $this->assertSame('frascos', $linha->embalagem_plural);
        $this->assertEquals(3, $linha->quantidade_por_embalagem);

        $conversao = DB::table('conversoes_insumo')->sole();
        $this->assertSame($r->json('conversao.id'), (int) $conversao->id);
        $this->assertSame($this->fazenda, (int) $conversao->fazenda_id);
        $this->assertSame($verm, (int) $conversao->insumo_id);
        $this->assertSame('frasco', $conversao->unidade_antes);
        $this->assertSame('dose', $conversao->unidade_depois);
        $this->assertEquals(3, $conversao->quantidade_por_embalagem);
        $this->assertEquals(7, $conversao->quantidade_antes);
        $this->assertEquals(21, $conversao->quantidade_depois);
        $this->assertEquals(100.00, $conversao->valor_referencia_antes);
        $this->assertSame($item, (int) $conversao->ultimo_item_compra_id);
        $this->assertNull($conversao->ultimo_consumo_id);
        $this->assertNull($conversao->ultima_compra_desfeita_id);
        $this->assertSame($this->usuarioId, (int) $conversao->usuario_id);
        $this->assertSame('conv-1', $conversao->chave_idempotencia);
        $evento = EventoDominio::where('tipo', 'insumo_convertido')->sole();
        $this->assertSame($this->fazenda, (int) $evento->fazenda_id);
        $this->assertSame($verm, $evento->payload['insumo_id']);
    }

    public function test_converter_sacos_em_kg_e_unidades_em_metros(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Sal proteinado', 'unidade' => 'saco'], 'quantidade' => 30, 'valor_unitario' => 88],
            ['insumo_novo' => ['nome' => 'Bobina de fio', 'unidade' => 'unidade'], 'quantidade' => 6, 'valor_unitario' => 14.90],
        ], '2026-12-03', 'saco-1');

        $this->converter($this->linha('Sal proteinado')->id, ['unidade_nova' => 'kg', 'quantidade_por_embalagem' => 25, 'embalagem' => 'saco', 'embalagem_plural' => 'sacos'], 'conv-saco')->assertStatus(201);
        $this->converter($this->linha('Bobina de fio')->id, ['unidade_nova' => 'm', 'quantidade_por_embalagem' => 250, 'embalagem' => 'bobina', 'embalagem_plural' => 'bobinas'], 'conv-bobina')->assertStatus(201);

        $sal = $this->linha('Sal proteinado');
        $this->assertSame('kg', $sal->unidade);
        $this->assertEquals(750, $sal->quantidade, 'os 30 sacos viram 750 kg');
        $this->assertEquals(3.52, $sal->valor_referencia);
        $this->assertEquals(88.00, $sal->preco_embalagem_referencia);
        $bobina = $this->linha('Bobina de fio');
        $this->assertSame('m', $bobina->unidade);
        $this->assertEquals(1500, $bobina->quantidade);
        $this->assertEquals(0.06, $bobina->valor_referencia, '14,90 / 250 = 0,0596, arredondado');
        $this->assertSame('bobinas', $bobina->embalagem_plural);
        $this->assertEquals(14.90, $bobina->preco_embalagem_referencia);
    }

    public function test_a_conversao_guarda_o_limite_do_antes_e_do_depois_pelo_maior_id_de_cada_movimento(): void
    {
        [$vacina, , $segunda] = $this->vacinaEmFrascos();
        $consumo = (int) $this->usar($vacina, 2, 'frasco', 'vac-uso-1')->assertStatus(201)->json('consumo.id');
        $this->desfazerCompra($segunda, 'vac-desfaz-2')->assertStatus(201);
        $itemDaSegunda = (int) DB::table('compra_insumo_itens')->where('compra_insumo_id', $segunda)->value('id');
        $desfeita = (int) DB::table('compras_insumo_desfeitas')->where('compra_insumo_id', $segunda)->value('id');

        $this->converter($vacina, [], 'conv-limites')->assertStatus(201);

        $conversao = DB::table('conversoes_insumo')->sole();
        $this->assertSame($itemDaSegunda, (int) $conversao->ultimo_item_compra_id, 'o item da compra desfeita também tem id');
        $this->assertSame($consumo, (int) $conversao->ultimo_consumo_id);
        $this->assertSame($desfeita, (int) $conversao->ultima_compra_desfeita_id);
        $this->assertEquals(200, $this->linha('Vacina contra aftosa')->quantidade, '(6 - 2) frascos x 50 doses');
    }

    public function test_o_reenvio_da_conversao_nao_converte_de_novo(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $primeiro = $this->converter($vacina, [], 'conv-2')->assertStatus(201);

        $reenvio = $this->converter($vacina, [], 'conv-2')->assertOk();

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $reenvio->assertJsonPath('conversao.id', $primeiro->json('conversao.id'));
        $this->assertEquals(500, $this->linha('Vacina contra aftosa')->quantidade);
        $this->assertSame(1, DB::table('conversoes_insumo')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_convertido')->count());
    }

    public function test_as_recusas_da_conversao_nao_deixam_efeito(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 7, 'valor_unitario' => 100],
            ['insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm', 'embalagem' => 'bola', 'embalagem_plural' => 'bolas', 'quantidade_por_embalagem' => 1000], 'quantidade_embalagens' => 4, 'preco_embalagem' => 620],
            ['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 130, 'valor_unitario' => 4.35],
        ], '2026-12-03', 'recusas-1');
        $verm = $this->linha('Vermífugo Ivermax')->id;
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $antes = DB::table('insumos')->orderBy('id')->get()->map(fn ($i) => (array) $i)->all();
        $eventos = DB::table('eventos_dominio')->count();

        $this->converter($this->linha('Arame ovalado 16x14')->id, ['unidade_nova' => 'dose'], 'r-1')->assertStatus(422);
        $this->converter($this->linha('Mineral')->id, ['unidade_nova' => 'dose'], 'r-2')->assertStatus(422);
        foreach (['tonelada', 'frasco', 'saco', 'unidade', 'galão'] as $i => $nova) {
            $this->converter($verm, ['unidade_nova' => $nova], "r-nova-{$i}")->assertStatus(422);
        }
        $this->converter($verm, ['quantidade_por_embalagem' => 0], 'r-3')->assertStatus(422);
        $this->converter($verm, ['quantidade_por_embalagem' => -3], 'r-4')->assertStatus(422);
        $this->converter($verm, ['quantidade_por_embalagem' => 0.004], 'r-4b')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Quanto vem em cada frasco tem de ser maior que zero.');
        $this->converter($verm, ['embalagem' => null, 'embalagem_plural' => null], 'r-5')->assertStatus(422);
        $this->converter($verm, [], 'r-6', $vizinha)->assertStatus(422);
        $this->converter(999999, [], 'r-7')->assertStatus(422);
        $this->auth()->postJson("/api/insumos/{$verm}/conversao", ['fazenda_id' => $this->fazenda, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 3, 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos'])->assertStatus(422);

        $this->assertEquals($antes, DB::table('insumos')->orderBy('id')->get()->map(fn ($i) => (array) $i)->all());
        $this->assertSame(0, DB::table('conversoes_insumo')->count());
        $this->assertSame($eventos, DB::table('eventos_dominio')->count());
    }

    // ---- depois de converter ---------------------------------------------------------------------

    public function test_depois_da_conversao_a_unidade_que_a_tela_velha_mostrou_e_recusada_em_todo_lugar(): void
    {
        // A compra é de 08/12: o hoje do teste vai para lá (a compra não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-08 15:00:00', 'UTC'));
        [$vacina] = $this->vacinaEmFrascos();
        $this->converter($vacina, [], 'conv-3')->assertStatus(201);
        $antes = $this->contagens();
        $mensagem = 'A unidade de Vacina contra aftosa mudou para dose. Confira a quantidade.';

        $this->usar($vacina, 20, 'frasco', 'depois-1')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->comprar([['insumo_id' => $vacina, 'quantidade' => 2, 'valor_unitario' => 95, 'unidade' => 'frasco']], '2026-12-08', 'depois-2')->assertStatus(422)->assertJsonPath('mensagem', $mensagem);
        $this->auth()->postJson('/api/eventos-saude', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$this->animalNovo()], 'insumo_id' => $vacina, 'quantidade' => 2, 'unidade' => 'frasco',
            'descricao' => 'Vacinação', 'data_aplicacao' => '2026-12-08 10:00:00', 'chave_idempotencia' => 'depois-3',
        ])->assertStatus(422)->assertJsonPath('mensagem', $mensagem);

        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(500, $this->linha('Vacina contra aftosa')->quantidade);
        $this->usar($vacina, 20, 'dose', 'depois-4')->assertStatus(201);
        $this->assertEquals(480, $this->linha('Vacina contra aftosa')->quantidade);
    }

    private function animalNovo(): int
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3111, 'status' => 'ativo'])->id;
    }

    public function test_comprar_em_frascos_depois_da_conversao_entra_em_doses(): void
    {
        // A compra é de 09/12: o hoje do teste vai para lá (a compra não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        [$vacina] = $this->vacinaEmFrascos();
        $this->converter($vacina, [], 'conv-4')->assertStatus(201);

        $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 3, 'preco_embalagem' => 90.10, 'quantidade_por_embalagem' => 50]], '2026-12-09', 'depois-5');

        $linha = $this->linha('Vacina contra aftosa');
        $this->assertEquals(650, $linha->quantidade);
        $this->assertEquals(1.80, $linha->valor_referencia, '90,10 / 50 = 1,802');
        $this->assertEquals(90.10, $linha->preco_embalagem_referencia);
        $this->assertEquals(270.30, DB::table('compras_insumo')->orderByDesc('id')->value('valor_total'));
    }

    // ---- os desfazeres de antes da conversão (LP27) ----------------------------------------------

    public function test_desfazer_um_uso_de_antes_da_conversao_devolve_a_quantidade_vezes_o_fator(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 100]], '2026-12-01', 'uso-antes-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $uso = (int) $this->usar($vacina, 2, 'frasco', 'uso-antes-uso')->assertStatus(201)->json('consumo.id');
        $this->converter($vacina, [], 'uso-antes-conv')->assertStatus(201);
        $this->assertEquals(500, $this->linha('Vacina contra aftosa')->quantidade);

        $r = $this->desfazerUso($uso, 'uso-antes-desfaz')->assertStatus(201);

        $this->assertEquals(600, $r->json('insumo.quantidade'), '2 frascos x 50 doses voltam');
        $this->assertEquals(600, $this->linha('Vacina contra aftosa')->quantidade);
    }

    public function test_so_conta_o_fator_das_conversoes_que_nao_foram_desfeitas(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 100]], '2026-12-01', 'dupla-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $uso = (int) $this->usar($vacina, 2, 'frasco', 'dupla-uso')->assertStatus(201)->json('consumo.id');
        $primeira = (int) $this->converter($vacina, [], 'dupla-conv-1')->assertStatus(201)->json('conversao.id');
        $this->desfazerConversao($primeira, 'dupla-desfaz-1')->assertStatus(201);
        $this->assertEquals(10, $this->linha('Vacina contra aftosa')->quantidade);
        $this->converter($vacina, ['quantidade_por_embalagem' => 30], 'dupla-conv-2')->assertStatus(201);
        $this->assertEquals(300, $this->linha('Vacina contra aftosa')->quantidade);

        $this->desfazerUso($uso, 'dupla-desfaz-uso')->assertStatus(201);

        $this->assertEquals(360, $this->linha('Vacina contra aftosa')->quantidade, '2 frascos x 30 doses: a conversão desfeita não conta');
    }

    public function test_desfazer_uma_compra_de_antes_da_conversao_tira_a_quantidade_vezes_o_fator_e_a_recusa_diz_o_numero_de_agora(): void
    {
        [$vacina, , $segunda] = $this->vacinaEmFrascos();
        $this->converter($vacina, [], 'compra-antes-conv')->assertStatus(201);
        $uso = (int) $this->usar($vacina, 380, 'dose', 'compra-antes-uso')->assertStatus(201)->json('consumo.id');
        $this->assertEquals(120, $this->linha('Vacina contra aftosa')->quantidade);

        $this->desfazerCompra($segunda, 'compra-antes-desfaz-1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: o insumo Vacina contra aftosa tem 120 doses no estoque e esta compra trouxe 200 doses. O que já foi usado não volta ao estoque.');
        $this->assertEquals(120, $this->linha('Vacina contra aftosa')->quantidade);
        $this->assertSame(0, DB::table('compras_insumo_desfeitas')->count());

        $this->desfazerUso($uso, 'compra-antes-desfaz-uso')->assertStatus(201);
        $this->desfazerCompra($segunda, 'compra-antes-desfaz-2')->assertStatus(201);

        $this->assertEquals(300, $this->linha('Vacina contra aftosa')->quantidade, '(500 - 4 frascos x 50 doses)');
    }

    // ---- desfazer a conversão --------------------------------------------------------------------

    public function test_desfazer_a_conversao_volta_a_unidade_a_quantidade_a_embalagem_e_as_duas_referencias(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $antes = (array) $this->linha('Vacina contra aftosa');
        $conversao = (int) $this->converter($vacina, [], 'dc-1')->assertStatus(201)->json('conversao.id');
        $this->assertSame($conversao, $this->estoque($vacina)['insumo']['conversao_id']);

        $r = $this->desfazerConversao($conversao, 'dc-desfaz-1')->assertStatus(201);

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('conversao.id', $conversao);
        $r->assertJsonPath('insumo.unidade', 'frasco');
        // Todas as colunas voltam ao que eram, menos o updated_at: a conversão e o desfazer gravam no insumo de verdade,
        // e os dois podem cair em segundos diferentes (o teste falhava assim, de vez em quando).
        $depois = (array) $this->linha('Vacina contra aftosa');
        unset($antes['updated_at'], $depois['updated_at']);
        $this->assertEquals($antes, $depois);
        $this->assertNull($this->estoque($vacina)['insumo']['conversao_id']);
        $desfeito = DB::table('desfazeres')->where('tipo', 'conversao_insumo')->sole();
        $this->assertSame($conversao, (int) $desfeito->registro_id);
        $this->assertSame($this->usuarioId, (int) $desfeito->usuario_id);
        $this->assertSame('dc-desfaz-1', $desfeito->chave_idempotencia);
        $this->assertSame($this->fazenda, (int) EventoDominio::where('tipo', 'conversao_de_insumo_desfeita')->sole()->fazenda_id);
        $this->assertSame(1, DB::table('conversoes_insumo')->count(), 'a conversão fica (a tabela é de fatos)');
    }

    public function test_o_reenvio_do_desfazer_da_conversao_e_outra_chave_nao_desfazem_de_novo(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $conversao = (int) $this->converter($vacina, [], 'dc-2')->assertStatus(201)->json('conversao.id');
        $this->desfazerConversao($conversao, 'dc-desfaz-2')->assertStatus(201);

        $this->desfazerConversao($conversao, 'dc-desfaz-2')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->desfazerConversao($conversao, 'dc-desfaz-2-outra')->assertStatus(422);

        $this->assertEquals(10, $this->linha('Vacina contra aftosa')->quantidade);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
    }

    public function test_desfazer_a_conversao_com_fator_quebrado_volta_ao_estoque_exato_de_antes(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Sal mineral 25', 'unidade' => 'saco'], 'quantidade' => 1.25, 'valor_unitario' => 96.40]], '2026-12-03', 'sal-1');
        $sal = $this->linha('Sal mineral 25')->id;
        $conversao = (int) $this->converter($sal, ['unidade_nova' => 'kg', 'quantidade_por_embalagem' => 0.5, 'embalagem' => 'saco', 'embalagem_plural' => 'sacos'], 'sal-conv')
            ->assertStatus(201)->json('conversao.id');
        $this->assertEquals(0.63, $this->linha('Sal mineral 25')->quantidade, '1,25 x 0,5 = 0,625, arredondado');

        $this->desfazerConversao($conversao, 'sal-desfaz')->assertStatus(201);

        $linha = $this->linha('Sal mineral 25');
        $this->assertSame('saco', $linha->unidade);
        $this->assertEquals(1.25, $linha->quantidade, 'o estoque de antes, e não 0,63 / 0,5 = 1,26');
        $this->assertEquals(96.40, $linha->valor_referencia);
    }

    public function test_depois_de_desfazer_a_conversao_os_desfazeres_de_antes_valem_sem_fator(): void
    {
        [$vacina, $primeira] = $this->vacinaEmFrascos();
        $conversao = (int) $this->converter($vacina, [], 'dc-3')->assertStatus(201)->json('conversao.id');
        $this->desfazerConversao($conversao, 'dc-desfaz-3')->assertStatus(201);

        $this->desfazerCompra($primeira, 'dc-desfaz-compra')->assertStatus(201);

        $this->assertEquals(4, $this->linha('Vacina contra aftosa')->quantidade);
    }

    // As datas ficam até 07/12: a CI roda também com o relógio às 23h30 de 07/12 (TESTE_RELOGIO), e o uso e a vacina recusam o dia depois de hoje.
    public function test_recusa_desfazer_a_conversao_se_veio_um_uso_uma_compra_ou_uma_vacina_depois(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $conversao = (int) $this->converter($vacina, [], 'dc-4')->assertStatus(201)->json('conversao.id');
        $animal = $this->animalNovo();

        $uso = (int) $this->usar($vacina, 15, 'dose', 'dc-uso', '2026-12-06')->assertStatus(201)->json('consumo.id');
        $this->desfazerConversao($conversao, 'dc-r1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, houve o uso de 06/12/2026. Desfaça esse uso antes.');
        $this->desfazerUso($uso, 'dc-uso-desfaz')->assertStatus(201);

        $compra = $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 2, 'preco_embalagem' => 95.25]], '2026-12-06', 'dc-compra');
        $this->assertStringStartsWith('Não dá para desfazer: depois da mudança, houve a compra de 06/12/2026.', $this->desfazerConversao($conversao, 'dc-r2')->assertStatus(422)->json('mensagem'));
        $this->desfazerCompra($compra, 'dc-compra-desfaz')->assertStatus(201);

        $evento = (int) $this->auth()->postJson('/api/eventos-saude', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal], 'insumo_id' => $vacina, 'quantidade' => 7, 'unidade' => 'dose',
            'descricao' => 'Vacinação', 'data_aplicacao' => '2026-12-06 09:00:00', 'chave_idempotencia' => 'dc-saude',
        ])->assertStatus(201)->json('evento.id');
        $this->assertStringStartsWith('Não dá para desfazer: depois da mudança, houve a vacina de 06/12/2026.', $this->desfazerConversao($conversao, 'dc-r3')->assertStatus(422)->json('mensagem'));
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
        $this->assertEquals('dose', $this->linha('Vacina contra aftosa')->unidade);

        $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'dc-saude-desfaz'])->assertStatus(201);
        $this->desfazerConversao($conversao, 'dc-ok')->assertStatus(201);
        $this->assertSame('frasco', $this->linha('Vacina contra aftosa')->unidade, 'com tudo de depois desfeito, a conversão se desfaz');
        $this->assertEquals(10, $this->linha('Vacina contra aftosa')->quantidade);
    }

    public function test_recusa_desfazer_a_conversao_se_um_movimento_de_antes_foi_desfeito_depois_dela(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 4, 'valor_unitario' => 91.50]], '2026-12-03', 'dc5-0');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $compra = $this->comprarOk([['insumo_id' => $vacina, 'quantidade' => 6, 'valor_unitario' => 100]], '2026-12-05', 'dc5-1');
        $conversao = (int) $this->converter($vacina, [], 'dc5-conv')->assertStatus(201)->json('conversao.id');
        $this->desfazerCompra($compra, 'dc5-desfaz-compra')->assertStatus(201);
        $this->assertEquals(200, $this->linha('Vacina contra aftosa')->quantidade);

        $this->desfazerConversao($conversao, 'dc5-r1')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não dá para desfazer: depois da mudança, a compra de 05/12/2026 foi desfeita, e o estoque já mudou na unidade nova.');

        $this->assertSame('dose', $this->linha('Vacina contra aftosa')->unidade);
        $this->assertEquals(200, $this->linha('Vacina contra aftosa')->quantidade);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
    }

    public function test_recusa_desfazer_a_conversao_se_um_uso_de_antes_foi_desfeito_depois_dela(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 100]], '2026-12-01', 'dc6-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $uso = (int) $this->usar($vacina, 2, 'frasco', 'dc6-uso')->assertStatus(201)->json('consumo.id');
        $conversao = (int) $this->converter($vacina, [], 'dc6-conv')->assertStatus(201)->json('conversao.id');
        $this->desfazerUso($uso, 'dc6-desfaz-uso')->assertStatus(201);

        $this->desfazerConversao($conversao, 'dc6-r1')->assertStatus(422);

        $this->assertSame('dose', $this->linha('Vacina contra aftosa')->unidade);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
    }

    public function test_desfazer_a_conversao_de_outra_fazenda_ou_que_nao_existe_e_recusado(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $conversao = (int) $this->converter($vacina, [], 'dc-7')->assertStatus(201)->json('conversao.id');
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;

        $this->desfazerConversao($conversao, 'dc-r-alheio', $vizinha)->assertStatus(422);
        $this->desfazerConversao(999999, 'dc-r-inexistente')->assertStatus(422);
        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);

        $this->assertSame('dose', $this->linha('Vacina contra aftosa')->unidade);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'conversao_insumo')->count());
    }

    // ---- a leitura do estoque depois da conversão (LP30) -----------------------------------------

    public function test_a_leitura_traz_a_unidade_de_cada_movimento_e_a_soma_na_unidade_de_agora(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 100]], '2026-12-01', 'leit-1');
        $vacina = $this->linha('Vacina contra aftosa')->id;
        $this->usar($vacina, 2, 'frasco', 'leit-uso-antes', '2026-12-02')->assertStatus(201);
        $conversao = (int) $this->converter($vacina, [], 'leit-conv')->assertStatus(201)->json('conversao.id');
        $this->usar($vacina, 130, 'dose', 'leit-uso-depois', '2026-12-05')->assertStatus(201);
        $this->comprarOk([['insumo_id' => $vacina, 'quantidade_embalagens' => 3, 'preco_embalagem' => 91.50]], '2026-12-06', 'leit-2');
        $this->assertEquals(520, $this->linha('Vacina contra aftosa')->quantidade);

        $leitura = $this->estoque($vacina);

        $movimentos = collect($leitura['movimentos']);
        $compras = $movimentos->where('tipo', 'compra')->keyBy('data');
        $this->assertSame('frasco', $compras['2026-12-01']['unidade']);
        $this->assertEquals(12, $compras['2026-12-01']['quantidade']);
        $this->assertSame('dose', $compras['2026-12-06']['unidade']);
        $this->assertEquals(150, $compras['2026-12-06']['quantidade']);
        $usos = $movimentos->where('tipo', 'uso')->keyBy('data');
        $this->assertSame('frasco', $usos['2026-12-02']['unidade']);
        $this->assertEquals(-2, $usos['2026-12-02']['quantidade']);
        $this->assertSame('dose', $usos['2026-12-05']['unidade']);
        $this->assertEquals(-130, $usos['2026-12-05']['quantidade']);
        $mudanca = $movimentos->where('tipo', 'conversao')->sole();
        $this->assertSame($conversao, $mudanca['conversao_id']);
        $this->assertSame('frasco', $mudanca['antes']['unidade']);
        $this->assertEquals(10, $mudanca['antes']['quantidade']);
        $this->assertSame('dose', $mudanca['depois']['unidade']);
        $this->assertEquals(500, $mudanca['depois']['quantidade']);
        $this->assertEquals(520, $leitura['soma_dos_movimentos'], '(12 - 2) x 50 - 130 + 150: os de antes, vezes o fator; a conversão não soma');
        $this->assertEquals($this->linha('Vacina contra aftosa')->quantidade, $leitura['soma_dos_movimentos']);
    }

    public function test_a_lista_do_estoque_da_conversao_desfeita_volta_a_mostrar_tudo_na_unidade_de_antes(): void
    {
        [$vacina] = $this->vacinaEmFrascos();
        $conversao = (int) $this->converter($vacina, [], 'leit-3')->assertStatus(201)->json('conversao.id');
        $this->desfazerConversao($conversao, 'leit-desfaz')->assertStatus(201);

        $leitura = $this->estoque($vacina);

        $this->assertSame(['frasco', 'frasco'], collect($leitura['movimentos'])->where('tipo', 'compra')->pluck('unidade')->all());
        $this->assertEquals(10, $leitura['soma_dos_movimentos']);
    }
}
