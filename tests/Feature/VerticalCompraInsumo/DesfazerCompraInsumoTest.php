<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc4, achado B6: desfazer a compra de insumo
 * lançada por engano. A compra original não muda (INV-026): o desfazer é um
 * fato novo, com o valor de volta na data da compra. Recusa sem nenhum efeito
 * quando o estoque não basta (INV-035), quando já foi desfeita e quando a
 * compra é de outra fazenda.
 */
class DesfazerCompraInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    private function desfazer(int $compra, string $chave, ?int $fazenda = null)
    {
        return $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'chave_idempotencia' => $chave,
        ]);
    }

    /** @return array{0: int, 1: int, 2: int} o id do vermífugo e as duas compras (10 a R$ 42,00; 10 a R$ 45,00), 4 usados */
    private function vermifugoComprado2VezesEUsado4(): array
    {
        $primeira = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 10, 'valor_unitario' => 42],
        ], '2026-12-01', 'verm-1');
        $vermifugo = $this->insumoDe('Vermífugo Ivermax')->id;
        $segunda = $this->comprarOk([['insumo_id' => $vermifugo, 'quantidade' => 10, 'valor_unitario' => 45]], '2026-12-02', 'verm-2');
        $this->usarNaSaude($vermifugo, 4, 'verm-uso', 2, '2026-12-02 15:00:00', 'Vermifugação do lote 2')->assertStatus(201);

        return [$vermifugo, $primeira, $segunda];
    }

    public function test_efeitos_exatos_de_desfazer_a_segunda_compra(): void
    {
        [$vermifugo, $primeira, $segunda] = $this->vermifugoComprado2VezesEUsado4();
        $this->assertEquals(16, Insumo::find($vermifugo)->quantidade);
        $compraAntes = (array) DB::table('compras_insumo')->where('id', $segunda)->first();
        $itensAntes = DB::table('compra_insumo_itens')->where('compra_insumo_id', $segunda)->get()->all();
        $antes = $this->contagens();

        $resposta = $this->desfazer($segunda, 'desfaz-verm-2');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $insumo = Insumo::find($vermifugo);
        $this->assertEquals(6, $insumo->quantidade);
        $this->assertEquals(42, $insumo->valor_referencia, 'volta ao preço da compra anterior');

        $desfeita = DB::table('compras_insumo_desfeitas')->sole();
        $this->assertSame($segunda, (int) $desfeita->compra_insumo_id);
        $this->assertSame($this->usuarioId, (int) $desfeita->usuario_id);
        $this->assertSame($this->fazenda, (int) $desfeita->fazenda_id);
        $this->assertSame('desfaz-verm-2', $desfeita->chave_idempotencia);

        $obrigacao = ObrigacaoFinanceira::where('compra_insumo_desfeita_id', $desfeita->id)->sole();
        $this->assertSame('a_receber', $obrigacao->direcao);
        $this->assertEquals(450, $obrigacao->valor);
        $this->assertNull($obrigacao->compra_insumo_id);
        $this->assertSame($this->fazenda, (int) $obrigacao->fazenda_id);

        $forma = DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao->id)->sole();
        $this->assertSame('à vista', $forma->nome);
        $this->assertSame('dinheiro', $forma->unidade);
        $this->assertEquals(450, $forma->valor);
        $this->assertEquals(450, $forma->valor_liquidado_reais);
        $this->assertSame('2026-12-02', substr((string) $forma->data, 0, 10), 'na data da compra');
        $this->assertSame('2026-12-02', substr((string) $forma->vencimento, 0, 10));
        $this->assertSame('2026-12-02', substr((string) $forma->pago_em, 0, 10));

        $liquidada = EventoDominio::where('tipo', 'forma_pagamento_liquidada')->where('chave_idempotencia', "forma-pagamento-{$forma->id}:evento")->sole();
        $this->assertSame($obrigacao->id, $liquidada->payload['obrigacao_financeira_id']);
        $evento = EventoDominio::where('tipo', 'compra_insumo_desfeita')->sole();
        $this->assertSame('desfaz-verm-2:evento', $evento->chave_idempotencia);
        $this->assertSame($segunda, $evento->payload['compra_insumo_id']);
        $this->assertSame($this->fazenda, $evento->fazenda_id);

        $depois = $this->contagens();
        $this->assertSame($antes['compras_insumo_desfeitas'] + 1, $depois['compras_insumo_desfeitas']);
        $this->assertSame($antes['obrigacoes_financeiras'] + 1, $depois['obrigacoes_financeiras']);
        $this->assertSame($antes['formas_pagamento'] + 1, $depois['formas_pagamento']);
        $this->assertSame($antes['eventos_dominio'] + 2, $depois['eventos_dominio']);
        foreach (['compras_insumo', 'compra_insumo_itens', 'insumos', 'consumos_insumo', 'eventos_saude'] as $tabela) {
            $this->assertSame($antes[$tabela], $depois[$tabela], $tabela);
        }

        $this->assertSame($compraAntes, (array) DB::table('compras_insumo')->where('id', $segunda)->first(), 'a compra original não muda');
        $this->assertEquals($itensAntes, DB::table('compra_insumo_itens')->where('compra_insumo_id', $segunda)->get()->all());
        $this->assertNotSame($primeira, $segunda);
    }

    public function test_valor_de_referencia_vai_para_zero_quando_nao_ha_compra_anterior(): void
    {
        $unica = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Sal proteinado', 'unidade' => 'saco'], 'quantidade' => 25, 'valor_unitario' => 3.2],
        ], '2026-12-04', 'zero-1');

        $this->desfazer($unica, 'zero-desfaz')->assertStatus(201);

        $insumo = $this->insumoDe('Sal proteinado');
        $this->assertEquals(0, $insumo->quantidade);
        $this->assertEquals(0, $insumo->valor_referencia);
    }

    public function test_valor_de_referencia_fica_com_a_compra_mais_recente_que_nao_foi_desfeita(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Mineral', 'unidade' => 'kg'], 'quantidade' => 10, 'valor_unitario' => 5.5]], '2026-12-01', 'ref-1');
        $mineral = $this->insumoDe('Mineral')->id;
        $meio = $this->comprarOk([['insumo_id' => $mineral, 'quantidade' => 10, 'valor_unitario' => 6.75]], '2026-12-02', 'ref-2');
        $this->comprarOk([['insumo_id' => $mineral, 'quantidade' => 10, 'valor_unitario' => 7.9]], '2026-12-03', 'ref-3');

        $this->desfazer($meio, 'ref-desfaz')->assertStatus(201);

        $insumo = Insumo::find($mineral);
        $this->assertEquals(20, $insumo->quantidade);
        $this->assertEquals(7.9, $insumo->valor_referencia);
    }

    public function test_recusa_quando_o_estoque_e_menor_que_a_compra_com_a_unidade_na_mensagem(): void
    {
        $compra = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19],
        ], '2026-12-01', 'curto-1');
        $vacina = $this->insumoDe('Vacina contra aftosa')->id;
        $this->usarNaSaude($vacina, 8, 'curto-uso', 8)->assertStatus(201);
        $antes = $this->contagens();

        $resposta = $this->desfazer($compra, 'curto-desfaz');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Não dá para desfazer: o insumo Vacina contra aftosa tem 12 doses no estoque e esta compra trouxe 20. O que já foi usado não volta ao estoque.');
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(12, Insumo::find($vacina)->quantidade);
        $this->assertEquals(19, Insumo::find($vacina)->valor_referencia);
    }

    public function test_compra_com_dois_insumos_em_que_so_um_nao_basta_nao_muda_nenhum(): void
    {
        $compra = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19],
            ['insumo_novo' => ['nome' => 'Sal mineral 25kg', 'unidade' => 'kg'], 'quantidade' => 50, 'valor_unitario' => 4],
        ], '2026-12-01', 'dois-1');
        $vacina = $this->insumoDe('Vacina contra aftosa')->id;
        $sal = $this->insumoDe('Sal mineral 25kg')->id;
        $this->usarNaSaude($vacina, 8, 'dois-uso-vacina', 8)->assertStatus(201);
        $this->usarNaSaude($sal, 5, 'dois-uso-sal', 1, '2026-12-03 09:00:00', 'Suplemento do lote 1')->assertStatus(201);
        $antes = $this->contagens();

        $resposta = $this->desfazer($compra, 'dois-desfaz');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Não dá para desfazer: o insumo Vacina contra aftosa tem 12 doses no estoque e esta compra trouxe 20. O que já foi usado não volta ao estoque.');
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(12, Insumo::find($vacina)->quantidade);
        $this->assertEquals(45, Insumo::find($sal)->quantidade, 'o insumo que bastava também não mudou');
    }

    public function test_desfazer_a_primeira_depois_da_segunda_e_recusado_e_a_segunda_de_novo_diz_que_ja_foi_desfeita(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$vermifugo, $primeira, $segunda] = $this->vermifugoComprado2VezesEUsado4();
        $this->desfazer($segunda, 'seq-1')->assertStatus(201);
        $antes = $this->contagens();

        $daPrimeira = $this->desfazer($primeira, 'seq-2');
        $daSegundaDeNovo = $this->desfazer($segunda, 'seq-3');

        $daPrimeira->assertStatus(422);
        $this->assertStringContainsString('tem 6 frascos no estoque e esta compra trouxe 10', $daPrimeira->json('mensagem'));
        $daSegundaDeNovo->assertStatus(422);
        $daSegundaDeNovo->assertJsonPath('mensagem', 'Esta compra já foi desfeita em 03/12/2026.');
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(6, Insumo::find($vermifugo)->quantidade);
    }

    public function test_compra_de_outra_fazenda_e_compra_que_nao_existe_dao_a_mesma_resposta(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $outroFornecedor = $this->fornecedorNovo('Agropecuária Planalto', $outra);
        $alheia = DB::table('compras_insumo')->insertGetId([
            'fazenda_id' => $outra, 'fornecedor_id' => $outroFornecedor, 'chave_idempotencia' => 'alheia-1',
            'data_compra' => '2026-12-01', 'valor_total' => 90, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $antes = $this->contagens();

        $deOutra = $this->desfazer($alheia, 'alheia-desfaz');
        $inexistente = $this->desfazer(987654, 'alheia-desfaz-2');

        $deOutra->assertStatus(422);
        $deOutra->assertJsonPath('mensagem', 'Compra de insumo não encontrada.');
        $inexistente->assertStatus(422);
        $inexistente->assertJsonPath('mensagem', 'Compra de insumo não encontrada.');
        $this->assertSame($antes, $this->contagens());
    }

    public function test_o_mesmo_pedido_de_novo_e_reenvio_sem_efeito(): void
    {
        [$vermifugo, , $segunda] = $this->vermifugoComprado2VezesEUsado4();
        $this->desfazer($segunda, 'reenvio-1')->assertStatus(201);
        $antes = $this->contagens();

        $resposta = $this->desfazer($segunda, 'reenvio-1');

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(6, Insumo::find($vermifugo)->quantidade, 'saiu do estoque uma vez só');
    }

    public function test_guarda_da_obrigacao_recusa_compra_desfeita_com_a_pagar(): void
    {
        [, , $segunda] = $this->vermifugoComprado2VezesEUsado4();
        $this->desfazer($segunda, 'guarda-1')->assertStatus(201);
        $desfeita = DB::table('compras_insumo_desfeitas')->sole();

        $this->expectException(LogicException::class);
        ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_insumo_desfeita_id' => $desfeita->id, 'direcao' => 'a_pagar', 'valor' => 450]);
    }

    public function test_sem_token_retorna_401(): void
    {
        $this->postJson('/api/compras-insumo/1/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'x'])->assertStatus(401);
    }
}
