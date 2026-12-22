<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Lancamento;
use App\Models\Lote;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\CorrecaoCadastroService;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\MarcacaoCioService;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\NegociacaoService;
use App\Services\NomeDoAnimalService;
use App\Services\OutboxService;
use App\Services\PesagemService;
use App\Services\SeparacaoVendaService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (DE3, DE5, DE11): desfazer a compra de animais lançada por engano
 * (`POST /api/compras/{compra}/desfazer`). A compra original não muda (INV-026): o desfazer é um
 * fato novo. Os animais e a cria ao pé ficam `desfeito`, o pago na data da compra volta como
 * recebido na mesma data, as parcelas pendentes ficam canceladas, e cada fato que segura (DE5)
 * recusa com a frase do desenho 1, sem nenhum efeito. Valores diferentes em tudo (R3).
 */
class DesfazerCompraTest extends TestCase
{
    use PreparaCompraDesfazivel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    // ---- os efeitos -----------------------------------------------------------------

    public function test_efeitos_exatos_de_desfazer_a_compra_a_vista(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes();
        $lugar = $this->porNoLoteENoPiquete($c['animais']);
        $compraAntes = (array) DB::table('compras')->where('id', $c['compra'])->first();
        $itensAntes = DB::table('compra_itens')->where('compra_id', $c['compra'])->orderBy('id')->get()->all();
        $vistaAntes = (array) DB::table('formas_pagamento')->orderBy('id')->first();
        $antes = $this->retrato();

        $resposta = $this->desfazerCompra($c['compra'], 'desfaz-compra-1');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('compra.id', $c['compra']);

        // os cinco animais saem do rebanho no dia do desfazer e guardam o lote e o piquete (DE4)
        $animais = DB::table('animais')->whereIn('id', $c['animais'])->orderBy('id')->get();
        $this->assertCount(5, $animais);
        foreach ($animais as $animal) {
            $this->assertSame('desfeito', $animal->status);
            $this->assertSame($lugar['lote'], (int) $animal->lote_id);
            $this->assertSame($lugar['piquete'], (int) $animal->piquete_id);
            $this->assertSame('2026-12-08', substr((string) $animal->data_saida, 0, 10));
        }
        $this->assertSame(['2700.00', '2800.00', '2850.00', '2900.00', '3000.00'], $animais->pluck('custo_aquisicao')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all(), 'o custo não muda');

        // a compra e os itens não mudam (INV-026)
        $this->assertSame($compraAntes, (array) DB::table('compras')->where('id', $c['compra'])->first());
        $this->assertEquals($itensAntes, DB::table('compra_itens')->where('compra_id', $c['compra'])->orderBy('id')->get()->all());
        $this->assertSame($vistaAntes, (array) DB::table('formas_pagamento')->orderBy('id')->first(), 'o pagamento da compra não muda');

        // o pago na data da compra volta como recebido na mesma data
        $desfazer = DB::table('desfazeres')->sole();
        $obrigacao = ObrigacaoFinanceira::where('desfazer_id', $desfazer->id)->sole();
        $this->assertSame('a_receber', $obrigacao->direcao);
        $this->assertEquals(14250, $obrigacao->valor);
        $this->assertNull($obrigacao->compra_id);
        $this->assertSame($this->fazenda, (int) $obrigacao->fazenda_id);
        $forma = DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao->id)->sole();
        $this->assertSame('à vista', $forma->nome);
        $this->assertSame('dinheiro', $forma->unidade);
        $this->assertEquals(14250, $forma->valor);
        $this->assertEquals(14250, $forma->valor_liquidado_reais);
        $this->assertSame('2026-12-03', substr((string) $forma->data, 0, 10), 'na data da compra');
        $this->assertSame('2026-12-03', substr((string) $forma->vencimento, 0, 10));
        $this->assertSame('2026-12-03', substr((string) $forma->pago_em, 0, 10));
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'forma_pagamento_liquidada', 'chave_idempotencia' => "forma-pagamento-{$forma->id}:evento", 'usuario_id' => $this->usuarioId]);

        // as contagens: uma linha, uma obrigação, uma forma e dois eventos; nada mais nasce nem some
        $depois = $this->retrato();
        $this->assertSame($antes['desfazeres'] + 1, $depois['desfazeres']);
        $this->assertSame($antes['obrigacoes_financeiras'] + 1, $depois['obrigacoes_financeiras']);
        $this->assertSame($antes['formas_pagamento'] + 1, $depois['formas_pagamento']);
        $this->assertSame($antes['eventos_dominio'] + 2, $depois['eventos_dominio']);
        foreach (['compras', 'compra_itens', 'animais', 'vendas', 'mortes', 'lotes'] as $tabela) {
            $this->assertSame($antes[$tabela], $depois[$tabela], $tabela);
        }
        $this->assertNull(Lote::findOrFail($lugar['lote'])->desfeito_em, 'o lote não é desfeito');
    }

    public function test_a_carteira_recebe_o_dinheiro_de_volta_na_data_da_compra(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes();
        $this->desfazerCompra($c['compra'], 'desfaz-carteira')->assertStatus(201);

        app(OutboxService::class)->processarPendentes();

        $saida = Lancamento::where('tipo', 'saida')->sole();
        $entrada = Lancamento::where('tipo', 'entrada')->sole();
        $this->assertEquals(14250, $saida->valor);
        $this->assertEquals(14250, $entrada->valor);
        $this->assertSame('2026-12-03', substr((string) $saida->data_lancamento, 0, 10));
        $this->assertSame('2026-12-03', substr((string) $entrada->data_lancamento, 0, 10), 'o dinheiro volta na data da compra, não no dia do desfazer');
    }

    public function test_a_cria_ao_pe_fica_desfeita_junto_com_a_mae(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-com-cria', [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4200.00',
                'cria' => ['sexo' => 'macho', 'raca' => 'Nelore', 'preco_por_cabeca' => '1800.00']],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'preco_por_cabeca' => '4350.00',
                'cria' => ['sexo' => 'femea', 'raca' => 'Gir', 'preco_por_cabeca' => '1910.00']],
        ]);
        $this->assertCount(4, $c['animais']);

        $this->desfazerCompra($c['compra'], 'desfaz-cria')->assertStatus(201);

        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $c['animais'])->pluck('status')->unique()->all());
        $this->assertSame(0, Animal::where('fazenda_id', $this->fazenda)->where('status', 'ativo')->count());
        $this->assertEquals(12260, ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole()->valor);
    }

    public function test_a_compra_parcelada_devolve_so_o_pago_na_data_e_cancela_as_pendentes(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotesParcelados();
        $this->assertSame(2, $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->json('avisos.0.quantidade'), 'antes: as duas parcelas pendentes aparecem no Painel');
        [$entrada, $segunda, $terceira] = $c['parcelas'];
        $antes = $this->retrato();

        $this->desfazerCompra($c['compra'], 'desfaz-parcelada')->assertStatus(201);

        // só os 6.000 da entrada, paga na data da compra, voltam; os pendentes não foram pagos
        $obrigacao = ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole();
        $this->assertSame('a_receber', $obrigacao->direcao);
        $this->assertEquals(6000, $obrigacao->valor);
        $volta = DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao->id)->sole();
        $this->assertEquals(6000, $volta->valor_liquidado_reais);
        $this->assertSame('2026-12-03', substr((string) $volta->pago_em, 0, 10));

        // as pendentes ficam canceladas e sem pagamento; a entrada paga não é tocada
        foreach ([$segunda => 4750, $terceira => 3500] as $id => $valor) {
            $forma = DB::table('formas_pagamento')->where('id', $id)->sole();
            $this->assertNotNull($forma->cancelada_em, "a parcela {$id} fica cancelada");
            $this->assertNull($forma->pago_em);
            $this->assertEquals($valor, $forma->valor, 'o valor da parcela não muda');
        }
        $paga = DB::table('formas_pagamento')->where('id', $entrada)->sole();
        $this->assertNull($paga->cancelada_em);
        $this->assertSame('2026-12-03', substr((string) $paga->pago_em, 0, 10));

        // as parcelas canceladas somem das contas pendentes do Painel
        $avisos = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->json('avisos');
        $this->assertSame([], array_values(array_filter($avisos, fn ($a) => $a['tipo'] === 'contas_pendentes')));
        $this->assertSame($antes['eventos_dominio'] + 2, $this->retrato()['eventos_dominio'], 'só a entrada gera o evento de liquidada');
    }

    public function test_lista_e_detalhe_mostram_a_compra_desfeita_com_o_dia_e_quem_desfez(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-para-ler');
        $this->auth()->getJson("/api/compras?fazenda_id={$this->fazenda}")->assertJsonPath('compras.0.desfeita', null);
        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->desfazerCompra($c['compra'], 'desfaz-ler')->assertStatus(201);

        $lista = $this->auth()->getJson("/api/compras?fazenda_id={$this->fazenda}");
        $detalhe = $this->auth()->getJson("/api/compras/{$c['compra']}?fazenda_id={$this->fazenda}");

        $lista->assertStatus(200)->assertJsonPath('compras.0.desfeita.em', '2026-12-08')->assertJsonPath('compras.0.desfeita.por', 'Bruno Costa');
        $detalhe->assertStatus(200)->assertJsonPath('compra.desfeita.em', '2026-12-08')->assertJsonPath('compra.desfeita.por', 'Bruno Costa');
        $this->assertSame(['desfeito'], collect($detalhe->json('compra.animais'))->pluck('situacao.tipo')->unique()->all());
    }

    public function test_o_imposto_da_compra_desfeita_e_lido_como_zero(): void
    {
        $c = $this->comprarGarrotes();
        $antes = (array) DB::table('compras')->where('id', $c['compra'])->first();

        $this->desfazerCompra($c['compra'], 'desfaz-imposto')->assertStatus(201);

        $this->assertEquals(0, $antes['deducao_fiscal'], 'a compra grava a dedução sempre 0 (CompraService::calcularDeducaoFiscal)');
        $this->assertSame($antes, (array) DB::table('compras')->where('id', $c['compra'])->first());
        $this->assertSame(0, DB::table('lancamentos_fiscais')->count(), 'nenhum imposto nasce com o desfazer');
        $this->auth()->getJson("/api/compras?fazenda_id={$this->fazenda}")->assertJsonPath('compras.0.deducao_fiscal', '0.00');
    }

    // ---- o que não segura ------------------------------------------------------------

    public function test_o_lote_e_o_piquete_nao_seguram_o_desfazer(): void
    {
        $c = $this->comprarGarrotes();
        $lugar = $this->porNoLoteENoPiquete($c['animais']);

        $this->desfazerCompra($c['compra'], 'desfaz-lugar')->assertStatus(201);

        $this->assertSame(5, DB::table('animais')->where('lote_id', $lugar['lote'])->where('status', 'desfeito')->count());
        $this->assertSame(5, DB::table('animais')->where('piquete_id', $lugar['piquete'])->where('status', 'desfeito')->count());
    }

    public function test_o_fato_de_um_animal_de_outra_compra_nao_segura(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-a-desfazer');
        $outra = $this->comprarGarrotes('2026-12-04', 'compra-que-fica', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '3333.00'],
        ]);
        $this->vacinar($outra['animais'], '2026-12-05');

        $this->desfazerCompra($c['compra'], 'desfaz-sem-fato')->assertStatus(201);

        $this->assertSame('ativo', DB::table('animais')->where('id', $outra['animais'][0])->value('status'), 'o animal da outra compra fica como estava');
    }

    // ---- as recusas, com a frase do desenho 1 ---------------------------------------------

    /** @param  array{tipo: string, id: int, animal_id: ?int, data: string}  $fato */
    private function recusadoSemEfeito(int $compra, string $frase, array $fato): void
    {
        $antes = $this->retrato();

        $resposta = $this->desfazerCompra($compra, 'desfaz-recusado');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', $frase);
        $resposta->assertJsonPath('fato.tipo', $fato['tipo']);
        $resposta->assertJsonPath('fato.id', $fato['id']);
        $resposta->assertJsonPath('fato.animal_id', $fato['animal_id']);
        $resposta->assertJsonPath('fato.data', $fato['data']);
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_recusa_a_vacina_com_a_frase_do_desenho_1(): void
    {
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][2];
        $evento = $this->vacinar([$animal], '2026-12-05');

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} tomou Vacina contra aftosa em 05/12/2026. Desfaça a vacina antes.", [
            'tipo' => 'evento_saude', 'id' => $evento, 'animal_id' => $animal, 'data' => '2026-12-05',
        ]);
    }

    public function test_a_separacao_aberta_segura_o_desfazer_e_cancelada_deixa_passar(): void
    {
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][3];
        $separacao = app(SeparacaoVendaService::class)->registrar($this->usuarioId, $this->fazenda, [$animal, $c['animais'][4]], 6150.00, '2026-12-05', 'separacao-1', 'Frigorífico Rio Verde')['separacao'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} está separado para venda desde 05/12/2026. Cancele a separação antes.", [
            'tipo' => 'separacao_venda', 'id' => $separacao->id, 'animal_id' => $animal, 'data' => '2026-12-05',
        ]);

        // controle: a mesma separação cancelada deixa a compra se desfazer
        app(SeparacaoVendaService::class)->cancelar($this->usuarioId, $separacao->id, 'o comprador desistiu', 'separacao-1-cancelar');
        $this->desfazerCompra($c['compra'], 'desfaz-depois-de-cancelar')->assertStatus(201);
        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $c['animais'])->pluck('status')->unique()->values()->all());
    }

    public function test_nome_brinco_e_correcao_de_cadastro_nao_seguram_o_desfazer(): void
    {
        $c = $this->comprarGarrotes();
        [$a, $b, $d] = [$c['animais'][0], $c['animais'][1], $c['animais'][2]];
        app(NomeDoAnimalService::class)->nomear($this->usuarioId, $this->fazenda, $a, 'Trovão', 'nome-1');
        app(CorrecaoCadastroService::class)->corrigir($this->usuarioId, $this->fazenda, $b, ['identificacao' => '2041'], 'brinco errado', 'corrige-brinco');
        app(CorrecaoCadastroService::class)->corrigir($this->usuarioId, $this->fazenda, $d, ['raca' => 'Girolando'], null, 'corrige-raca');
        $this->assertSame(['Trovão', '2041', 'Girolando'], [DB::table('animais')->where('id', $a)->value('nome'), DB::table('animais')->where('id', $b)->value('identificacao'), DB::table('animais')->where('id', $d)->value('raca')]);

        $this->desfazerCompra($c['compra'], 'desfaz-com-nome')->assertStatus(201);

        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $c['animais'])->pluck('status')->unique()->values()->all());
    }

    public function test_recusa_a_pesagem(): void
    {
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][1];
        $pesagem = app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $animal, 452.5, '2026-12-05', 'pesagem-1')['pesagem'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} foi pesado em 05/12/2026. Desfaça a pesagem antes.", [
            'tipo' => 'pesagem', 'id' => $pesagem->id, 'animal_id' => $animal, 'data' => '2026-12-05',
        ]);
    }

    public function test_recusa_o_cio_marcado(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-vacas', [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4180.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4290.00'],
        ]);
        $vaca = $c['animais'][1];
        $touro = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 9100, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor'])->id;
        $marcacao = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $touro, '2026-12-06', 'cio-1')['marcacao'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: a vaca nº {$vaca} teve cio marcado em 06/12/2026. Desfaça a marcação do cio antes.", [
            'tipo' => 'marcacao_cio', 'id' => $marcacao->id, 'animal_id' => $vaca, 'data' => '2026-12-06',
        ]);
    }

    /** DE21, achado de passagem: o rufião do cio recebe a frase do rufião, e não a da vaca. */
    public function test_recusa_o_rufiao_de_um_cio_com_a_frase_do_rufiao(): void
    {
        $c = $this->comprarGarrotes('2026-12-03', 'compra-do-rufiao', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '5230.00'],
        ]);
        $boi = $c['animais'][0];
        Animal::where('id', $boi)->update(['funcao_reprodutiva' => 'rufiao']);
        $vaca = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 4770, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto'])->id;
        $marcacao = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $boi, '2026-12-06', 'cio-do-rufiao')['marcacao'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o boi nº {$boi} foi o rufião de um cio em 06/12/2026. Desfaça a marcação do cio antes.", [
            'tipo' => 'marcacao_cio', 'id' => $marcacao->id, 'animal_id' => $boi, 'data' => '2026-12-06',
        ]);
    }

    /** A jornada da QL1 = A: a compra recusada pelo cio, o cio desfeito, a compra desfeita. Com o exame no meio, são dois passos antes. */
    public function test_jornada_a_compra_recusada_pelo_cio_o_cio_desfeito_a_compra_desfeita(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes('2026-12-03', 'compra-da-jornada', [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4380.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4490.00'],
        ]);
        [$presa, $solta] = $c['animais'];
        $touro = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 9300, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor'])->id;
        $cio = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $presa, $touro, '2026-12-05', 'cio-da-jornada')['marcacao'];
        $exame = app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $presa, 'positivo', 'toque', '2026-12-07', 'exame-da-jornada')['confirmacao'];
        $this->assertSame('cio', $exame->base_parto);

        $this->desfazerCompra($c['compra'], 'jornada-1')->assertStatus(422);
        $this->auth()->postJson("/api/marcacoes-cio/{$cio->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'jornada-2'])->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$presa} teve a prenhez conferida em 07/12/2026. Desfaça o exame antes.");
        $this->auth()->postJson("/api/confirmacoes-prenhez/{$exame->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'jornada-3'])->assertStatus(201);
        $this->desfazerCompra($c['compra'], 'jornada-4')->assertStatus(422)
            ->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$presa} teve cio marcado em 05/12/2026. Desfaça a marcação do cio antes.");
        $this->auth()->postJson("/api/marcacoes-cio/{$cio->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'jornada-5'])->assertStatus(201);

        $this->desfazerCompra($c['compra'], 'jornada-6')->assertStatus(201);
        $this->assertSame(['desfeito', 'desfeito'], DB::table('animais')->whereIn('id', [$presa, $solta])->orderBy('id')->pluck('status')->all());
    }

    public function test_recusa_a_venda(): void
    {
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][3];
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$animal], 3510.75, '2026-12-06', 'venda-1')['venda'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} foi vendido em 06/12/2026. Anule a venda antes.", [
            'tipo' => 'venda', 'id' => $venda->id, 'animal_id' => $animal, 'data' => '2026-12-06',
        ]);
    }

    public function test_recusa_a_morte(): void
    {
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][4];
        $morte = app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$animal], 'raio', '2026-12-06', 'morte-1')['morte'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} morreu em 06/12/2026. Desfaça a morte antes.", [
            'tipo' => 'morte', 'id' => $morte->id, 'animal_id' => $animal, 'data' => '2026-12-06',
        ]);
    }

    public function test_recusa_a_transferencia(): void
    {
        Carbon::setTestNow('2026-12-06 15:00:00');
        $c = $this->comprarGarrotes();
        $animal = $c['animais'][0];
        $destino = $this->outraFazendaDoTitular();
        $transferencia = app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $destino, [$animal], 'transferencia-1')['transferencia'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} foi transferido em 06/12/2026. Desfaça a transferência antes.", [
            'tipo' => 'transferencia', 'id' => $transferencia->id, 'animal_id' => $animal, 'data' => '2026-12-06',
        ]);
    }

    public function test_recusa_a_parcela_paga_noutro_dia(): void
    {
        $c = $this->comprarGarrotesParcelados();
        Carbon::setTestNow('2026-12-05 15:00:00');
        $this->auth()->postJson("/api/formas-pagamento/{$c['parcelas'][1]}/liquidar", [])->assertStatus(200);
        Carbon::setTestNow('2026-12-08 15:00:00');

        $this->recusadoSemEfeito($c['compra'], 'Não dá para desfazer: a 2ª parcela da compra foi paga em 05/12/2026. Desfaça o pagamento antes.', [
            'tipo' => 'forma_pagamento', 'id' => $c['parcelas'][1], 'animal_id' => null, 'data' => '2026-12-05',
        ]);
    }

    public function test_com_dois_fatos_a_frase_cita_o_primeiro_pela_data(): void
    {
        $c = $this->comprarGarrotes();
        $tardio = $c['animais'][0];
        $cedo = $c['animais'][4];
        $this->vacinar([$tardio], '2026-12-07');
        $pesagem = app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $cedo, 410.25, '2026-12-05', 'pesagem-cedo')['pesagem'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$cedo} foi pesado em 05/12/2026. Desfaça a pesagem antes.", [
            'tipo' => 'pesagem', 'id' => $pesagem->id, 'animal_id' => $cedo, 'data' => '2026-12-05',
        ]);
    }

    public function test_a_compra_de_outra_fazenda_e_a_que_nao_existe_dao_a_mesma_recusa(): void
    {
        $c = $this->comprarGarrotes();
        $outra = $this->outraFazendaDoTitular();
        $antes = $this->retrato();

        $daOutraFazenda = $this->desfazerCompra($c['compra'], 'desfaz-fazenda-errada', [], $outra);
        $inexistente = $this->desfazerCompra(987654, 'desfaz-inexistente');

        $daOutraFazenda->assertStatus(422);
        $inexistente->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $daOutraFazenda->json('mensagem'), 'a compra de outra fazenda e a que não existe dão a mesma resposta');
        $this->assertSame($antes, $this->retrato());
    }

    // ---- a parcela paga com animal segura em qualquer dia (sessão principal, 12/12/2026) ----------------

    public function test_a_parcela_paga_com_animal_segura_ate_no_dia_da_compra_e_o_desfazer_do_pagamento_a_solta(): void
    {
        Carbon::setTestNow('2026-12-03 15:00:00');
        $c = $this->comprarGarrotesParcelados();
        [$entrada, $segunda] = $c['parcelas'];
        $entregue = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3100.45, 'status' => 'ativo']);
        // No mesmo dia da compra, a 2ª parcela (R$ 4.750,00) é paga com um animal que vale R$ 4.890,30; a diferença, em dinheiro.
        $this->auth()->postJson("/api/formas-pagamento/{$segunda}/liquidar", [
            'meio' => 'especie', 'animal_id' => $entregue->id, 'valor_animal' => 4890.30, 'acerto_diferenca' => 'dinheiro',
        ])->assertOk();
        $this->assertSame('2026-12-03', substr((string) DB::table('formas_pagamento')->where('id', $segunda)->value('pago_em'), 0, 10));

        // 1. o desfazer da compra recusa, mesmo no dia da compra: o animal entregue só volta pelo desfazer do pagamento
        $this->recusadoSemEfeito($c['compra'], 'Não dá para desfazer: a 2ª parcela da compra foi paga em 03/12/2026. Desfaça o pagamento antes.', [
            'tipo' => 'forma_pagamento', 'id' => $segunda, 'animal_id' => null, 'data' => '2026-12-03',
        ]);

        // 2. desfeito o pagamento, o desfazer da compra passa; o animal entregue voltou ao rebanho
        $this->auth()->postJson("/api/formas-pagamento/{$segunda}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-pagamento-2a'])->assertStatus(201);
        $this->assertSame('ativo', $entregue->fresh()->status);
        $this->desfazerCompra($c['compra'], 'desfaz-compra-depois-do-pagamento')->assertStatus(201);

        // só a entrada (6.000, paga na data) volta; a 2ª parcela, solta do animal, é pendente e fica cancelada
        $obrigacao = ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole();
        $this->assertEquals(6000, $obrigacao->valor);
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $segunda)->value('cancelada_em'));
        $this->assertNull(DB::table('formas_pagamento')->where('id', $entrada)->value('cancelada_em'));
        $this->assertSame('ativo', $entregue->fresh()->status, 'o animal entregue não é tocado pelo desfazer da compra');
    }

    public function test_controle_a_mesma_parcela_paga_em_dinheiro_no_mesmo_dia_nao_segura_e_o_valor_entra_na_volta(): void
    {
        Carbon::setTestNow('2026-12-03 15:00:00');
        $c = $this->comprarGarrotesParcelados();
        [, $segunda] = $c['parcelas'];
        $this->auth()->postJson("/api/formas-pagamento/{$segunda}/liquidar", ['meio' => 'dinheiro'])->assertOk();

        $this->desfazerCompra($c['compra'], 'desfaz-compra-controle')->assertStatus(201);

        $obrigacao = ObrigacaoFinanceira::whereNotNull('desfazer_id')->sole();
        $this->assertEquals(10750, $obrigacao->valor, 'a entrada de 6.000 e a 2ª parcela de 4.750, pagas na data da compra');
        $this->assertNull(DB::table('formas_pagamento')->where('id', $segunda)->value('cancelada_em'), 'a parcela paga não é cancelada');
    }

    // ---- a compra do Marketplace (achado da revisão R4 do PR #116) -------------------------------------

    /** INV-034 — a compra feita no Marketplace não se desfaz por aqui: a venda da outra fazenda continuaria valendo. */
    public function test_a_compra_do_marketplace_recusa_sem_efeito_e_a_venda_do_outro_lado_continua(): void
    {
        Kyc::create(['titular_id' => $this->titularId, 'status' => 'aprovado', 'verificado_em' => now()]);
        $titularVendedor = Titular::create(['documento' => '22333444000172', 'tipo_documento' => 'cnpj']);
        Kyc::create(['titular_id' => $titularVendedor->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $vendedora = Fazenda::create(['nome' => 'Fazenda Três Barras', 'estado' => 'MS', 'titular_id' => $titularVendedor->id])->id;
        $vendedor = Usuario::create(['nome' => 'Carla Mendes'])->id;
        Papel::create(['usuario_id' => $vendedor, 'fazenda_id' => $vendedora, 'papel' => 'dono']);
        $animais = collect([3120.40, 2985.15])
            ->map(fn (float $custo) => Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id)
            ->all();
        $anuncio = Anuncio::create(['fazenda_id' => $vendedora, 'preco_total' => 7480.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach($animais);

        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($this->usuarioId, $anuncio->id, $this->fazenda, 7215.90, 'neg-desfazer')['negociacao'];
        $servico->aceitar($vendedor, $negociacao->id);
        $servico->confirmarVendedor($vendedor, $negociacao->id);
        $servico->confirmarComprador($this->usuarioId, $negociacao->id);
        $negociacao->refresh();
        app(OutboxService::class)->processarPendentes();
        $this->assertNotNull($negociacao->compra_id);
        $compradosAqui = $this->animaisDaCompra((int) $negociacao->compra_id);
        $this->assertCount(2, $compradosAqui);
        $antes = $this->retrato();

        $resposta = $this->desfazerCompra((int) $negociacao->compra_id, 'desfaz-marketplace');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Feita no Marketplace: não se desfaz por aqui.');
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(['ativo', 'ativo'], Animal::whereIn('id', $compradosAqui)->orderBy('id')->pluck('status')->all());
        $this->assertSame(['vendido', 'vendido'], Animal::whereIn('id', $animais)->orderBy('id')->pluck('status')->all(), 'do lado da vendedora, nada muda');
        $this->assertEquals(7215.90, (float) Venda::findOrFail($negociacao->venda_id)->valor_bruto, 'a venda do outro lado continua valendo');
    }

    /** Controle: a compra comum, do mesmo jeito, se desfaz; quem recusa é a ligação com a negociação. */
    public function test_controle_a_compra_comum_se_desfaz(): void
    {
        Carbon::setTestNow('2026-12-03 15:00:00');
        $c = $this->comprarGarrotes();

        $this->desfazerCompra($c['compra'], 'desfaz-comum')->assertStatus(201);
        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    // ---- o parto como mãe segura (DE5, LC2.5, LC2.9) ---------------------------------------------------

    /** @return array{compra: int, animais: list<int>} a compra de uma vaca (R$ 3.150,00) e de um garrote (R$ 2.680,00) */
    private function comprarUmaVaca(): array
    {
        return $this->comprarGarrotes('2026-12-03', 'compra-vaca', [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '3150.00'],
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2680.00'],
        ]);
    }

    public function test_o_parto_da_vaca_comprada_segura_o_desfazer_da_compra_e_o_nascimento_desfeito_solta(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarUmaVaca();
        $vaca = $c['animais'][0];
        $nascimento = app(NascimentoService::class)->registrar($this->usuarioId, $this->fazenda, [['sexo' => 'femea', 'mae_id' => $vaca]], '2026-12-06', 'parto-vaca')['nascimento'];
        $bezerra = (int) $nascimento->animal_ids[0];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: a vaca nº {$vaca} teve um parto em 06/12/2026. Desfaça o nascimento antes.", [
            'tipo' => 'nascimento', 'id' => $bezerra, 'animal_id' => $vaca, 'data' => '2026-12-06',
        ]);
        $this->assertSame('ativo', DB::table('animais')->where('id', $vaca)->value('status'));

        // controle: com o nascimento desfeito, a compra se desfaz
        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $nascimento->id, 'desfaz-parto-vaca');
        $this->desfazerCompra($c['compra'], 'desfaz-compra-depois-do-parto')->assertStatus(201);
        $this->assertSame('desfeito', DB::table('animais')->where('id', $vaca)->value('status'));
    }

    public function test_o_parto_de_nascido_morto_fica_na_mae_e_segura_o_desfazer_da_compra(): void
    {
        Carbon::setTestNow('2026-12-09 15:00:00');
        $c = $this->comprarUmaVaca();
        $vaca = $c['animais'][0];
        $nascimento = app(NascimentoService::class)->registrar($this->usuarioId, $this->fazenda, [['nasceu_morto' => true, 'mae_id' => $vaca]], '2026-12-07', 'parto-morto')['nascimento'];

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: a vaca nº {$vaca} teve um parto em 07/12/2026. Desfaça o nascimento antes.", [
            'tipo' => 'nascimento', 'id' => $nascimento->id, 'animal_id' => $vaca, 'data' => '2026-12-07',
        ]);

        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $nascimento->id, 'desfaz-parto-morto');
        $this->desfazerCompra($c['compra'], 'desfaz-compra-depois-do-morto')->assertStatus(201);
    }

    // ---- a pesagem de chegada da compra (LP7) --------------------------------------------------------

    /** @return array{compra: int, animais: list<int>} a compra de 3 garrotes com o peso de chegada de 2 deles (1 por cabeça e 2 pelo total) */
    private function comprarComPesoNaChegada(string $dia = '2026-12-03', string $chave = 'compra-com-chegada'): array
    {
        return $this->comprarGarrotes($dia, $chave, [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2710.00', 'peso_chegada' => 412.5, 'peso_chegada_por' => 'cabeca'],
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Gir', 'preco_por_cabeca' => '2830.00', 'peso_chegada' => 801.5, 'peso_chegada_por' => 'total'],
        ]);
    }

    private function pesarNoCurral(array $pesos, string $dia, string $chave): void
    {
        $linhas = [];
        foreach ($pesos as $animal => $peso) {
            $linhas[] = ['animal_id' => $animal, 'peso' => $peso];
        }
        $this->auth()->postJson('/api/pesagens', [
            'fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'data' => $dia, 'chave_idempotencia' => $chave, 'pesagens' => $linhas,
        ])->assertStatus(201);
    }

    public function test_a_compra_com_peso_na_chegada_se_desfaz_e_leva_a_sessao_junto(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarComPesoNaChegada();
        $sessao = (int) DB::table('sessoes_pesagem')->where('modo', 'chegada')->value('id');
        $this->assertSame(3, DB::table('pesagens')->count());
        $pesagensAntes = DB::table('pesagens')->orderBy('id')->get()->all();
        $antes = $this->retrato();

        $resposta = $this->desfazerCompra($c['compra'], 'desfaz-compra-chegada');

        $resposta->assertStatus(201);
        $this->assertSame('desfeito', DB::table('animais')->whereIn('id', $c['animais'])->pluck('status')->unique()->sole());
        $this->assertSame(2, DB::table('desfazeres')->count(), 'a compra e a sessão de chegada dela');
        $daSessao = DB::table('desfazeres')->where('tipo', 'sessao_pesagem')->sole();
        $this->assertSame($sessao, (int) $daSessao->registro_id);
        $this->assertSame('desfaz-compra-chegada:pesagem', $daSessao->chave_idempotencia);
        $this->assertSame($this->usuarioId, (int) $daSessao->usuario_id);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'compra')->count());
        $evento = DB::table('eventos_dominio')->where('tipo', 'pesagem_desfeita')->sole();
        $this->assertSame('desfaz-compra-chegada:pesagem:evento', $evento->chave_idempotencia);
        $this->assertEquals($pesagensAntes, DB::table('pesagens')->orderBy('id')->get()->all(), 'as pesagens ficam: só a sessão se marca desfeita');
        $this->assertSame($antes['eventos_dominio'] + 3, $this->retrato()['eventos_dominio'], 'o evento do pagamento devolvido, o da compra desfeita e o da pesagem desfeita');
    }

    public function test_o_reenvio_do_desfazer_da_compra_com_chegada_nao_repete_a_sessao(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarComPesoNaChegada();
        $this->desfazerCompra($c['compra'], 'desfaz-chegada-reenvio')->assertStatus(201);
        $retrato = $this->retrato();

        $this->desfazerCompra($c['compra'], 'desfaz-chegada-reenvio')->assertStatus(200);

        $this->assertSame($retrato, $this->retrato());
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'sessao_pesagem')->count());
    }

    public function test_outra_pesagem_no_dia_da_compra_segura_mesmo_com_a_chegada(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarComPesoNaChegada('2026-12-03', 'compra-chegada-segura');
        $animal = $c['animais'][2];
        $this->pesarNoCurral([$animal => 455.25], '2026-12-03', 'curral-do-mesmo-dia');
        $pesagem = (int) DB::table('pesagens')->where('chave_idempotencia', "curral-do-mesmo-dia:animal-{$animal}")->value('id');

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} foi pesado em 03/12/2026. Desfaça a pesagem antes.", [
            'tipo' => 'pesagem', 'id' => $pesagem, 'animal_id' => $animal, 'data' => '2026-12-03',
        ]);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'sessao_pesagem')->count(), 'a sessão de chegada não se desfaz sozinha na recusa');
    }

    public function test_a_pesagem_de_outro_dia_depois_da_compra_segura_e_desfeita_deixa_passar(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarComPesoNaChegada('2026-12-03', 'compra-chegada-depois');
        $animal = $c['animais'][0];
        $this->pesarNoCurral([$animal => 468.75], '2026-12-06', 'curral-depois');
        $pesagem = (int) DB::table('pesagens')->where('chave_idempotencia', "curral-depois:animal-{$animal}")->value('id');

        $this->recusadoSemEfeito($c['compra'], "Não dá para desfazer: o garrote nº {$animal} foi pesado em 06/12/2026. Desfaça a pesagem antes.", [
            'tipo' => 'pesagem', 'id' => $pesagem, 'animal_id' => $animal, 'data' => '2026-12-06',
        ]);

        $sessaoDepois = (int) DB::table('sessoes_pesagem')->where('chave_idempotencia', 'curral-depois')->value('id');
        $this->auth()->postJson("/api/pesagens/{$sessaoDepois}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-curral-depois'])->assertStatus(201);
        $this->desfazerCompra($c['compra'], 'desfaz-compra-depois-da-pesagem')->assertStatus(201);
        $this->assertSame(3, DB::table('desfazeres')->count(), 'a pesagem de depois, a compra e a chegada');
    }

    public function test_a_chegada_ja_desfeita_a_mao_deixa_a_compra_passar_sem_outra_linha(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarComPesoNaChegada('2026-12-03', 'compra-chegada-a-mao');
        $sessao = (int) DB::table('sessoes_pesagem')->where('modo', 'chegada')->value('id');
        $this->auth()->postJson("/api/pesagens/{$sessao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-chegada-a-mao'])->assertStatus(201);

        $this->desfazerCompra($c['compra'], 'desfaz-compra-chegada-a-mao')->assertStatus(201);

        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'sessao_pesagem')->count(), 'a sessão já estava desfeita: nenhuma outra linha');
        $this->assertSame(0, DB::table('desfazeres')->where('chave_idempotencia', 'desfaz-compra-chegada-a-mao:pesagem')->count());
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'compra')->count());
    }
}
