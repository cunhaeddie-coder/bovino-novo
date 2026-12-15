<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\MarcacaoCio;
use App\Models\Venda;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\IntelligenciaMercadoService;
use App\Services\NascimentoService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Tests\Feature\VerticalDesfazer\Concerns\LancaReproducao;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * E4-A1.12 (DE9, DE10, DE11, LC18, LC23): os leitores mostram o que foi desfeito e o que foi anulado, um caso por leitor:
 * o detalhe de compras, a lista de vendas e a aba Versões, as parcelas (`numero_pagamento`, `cancelada_em`,
 * `pagamentos_desfeitos`), o Pagos e recebidos, a origem da conta que volta (`compra_desfeita`), a ficha do animal, a venda
 * da troca desfeita e a etapa fechada pela saída (que não entra na base do parto nem na ficha).
 *
 * O relógio de cada caso é posto na mão (UTC): 15h de Brasília, para o dia da fazenda e o de UTC serem o mesmo. Valores
 * diferentes entre si (R3).
 */
class LeitoresDoDesfazerTest extends TestCase
{
    use LancaReproducao;
    use PreparaCompraDesfazivel;
    use PreparaTroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Um animal ativo, de custo próprio, na fazenda do teste. */
    private function animal(float $custo, array $extra = []): Animal
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'] + $extra);
    }

    /** A venda à vista pelo serviço (a rota só tem o corpo simples). */
    private function vender(array $animais, float $valor, string $dia, string $chave): Venda
    {
        return app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, $animais, $valor, "{$dia} 10:00:00", $chave)['venda'];
    }

    private function lerVendas(): array
    {
        return $this->auth()->getJson("/api/vendas?fazenda_id={$this->fazenda}")->assertOk()->json('vendas');
    }

    // ---------------------------------------------------------------- compras

    public function test_o_detalhe_da_compra_traz_a_compra_desfeita_e_os_animais_desfeitos(): void
    {
        Carbon::setTestNow('2026-12-04 15:00:00');
        $c = $this->comprarGarrotes('2026-12-03', 'leitor-compra');
        $this->auth()->getJson("/api/compras/{$c['compra']}?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('compra.desfeita', null);

        Carbon::setTestNow('2026-12-09 02:30:00'); // 23h30 de 08/12 em Brasília
        $this->desfazerCompra($c['compra'], 'desfaz-leitor-compra')->assertStatus(201);

        $detalhe = $this->auth()->getJson("/api/compras/{$c['compra']}?fazenda_id={$this->fazenda}")->assertOk();
        $detalhe->assertJsonPath('compra.desfeita.em', '2026-12-08')->assertJsonPath('compra.desfeita.por', 'Bruno Costa');
        $this->assertSame(['desfeito'], collect($detalhe->json('compra.animais'))->pluck('situacao.tipo')->unique()->all());
        $this->assertSame('2026-12-08', $detalhe->json('compra.animais.0.situacao.data'));
        $this->auth()->getJson("/api/compras?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('compras.0.desfeita.em', '2026-12-08');
    }

    // ---------------------------------------------------------------- vendas

    public function test_a_lista_mostra_a_cadeia_anulada_pela_versao_de_antes_e_a_aba_versoes_mostra_a_anulacao(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $a = $this->animal(612.40)->id;
        $b = $this->animal(845.15)->id;
        $c = $this->animal(1033.70)->id;
        $original = $this->vender([$a, $b, $c], 6480.00, '2026-11-20', 'venda-que-nao-houve');
        $corrigida = app(VendaService::class)->corrigir($this->usuarioId, $original->id, [$a, $b], 4310.55, 'corrige-antes-de-anular')['venda'];
        $viva = $this->vender([$this->animal(701.25)->id], 2290.80, '2026-11-25', 'venda-que-ficou');

        Carbon::setTestNow('2026-12-10 15:00:00');
        $this->auth()->postJson("/api/vendas/{$corrigida->id}/anular", ['chave_idempotencia' => 'anula-leitor'])->assertStatus(201);
        $anulacao = Venda::where('anulacao', true)->sole();

        $lista = collect($this->lerVendas());
        $this->assertCount(2, $lista, 'a cadeia anulada e a viva, cada uma uma vez');
        $daCadeia = $lista->firstWhere('id', $corrigida->id);
        $this->assertNotNull($daCadeia, 'a lista mostra a versão de antes da anulação, não a anulação');
        $this->assertNull($lista->firstWhere('id', $anulacao->id));
        $this->assertSame('4310.55', $daCadeia['valor_bruto']);
        $this->assertSame([$a, $b], $daCadeia['animal_ids']);
        $this->assertSame(['em' => '2026-12-10', 'por' => 'Bruno Costa', 'anulacao_id' => $anulacao->id], $daCadeia['anulada']);
        $this->assertNull($daCadeia['desfeita']);
        $this->assertSame('direta', $daCadeia['canal']);
        $this->assertSame(['612.40', '845.15'], array_values($daCadeia['custos_por_animal']), 'o custo gravado da versão que foi vendida');
        $this->assertNull($lista->firstWhere('id', $viva->id)['anulada']);

        // A aba Versões: a anulação, com zero animais e R$ 0,00 (desenho 3); a receita e o imposto são os da versão atual.
        $detalhe = $this->auth()->getJson("/api/vendas/{$anulacao->id}?fazenda_id={$this->fazenda}")->assertOk()->json('venda');
        $this->assertTrue($detalhe['anulacao']);
        $this->assertSame([], $detalhe['animais']);
        $this->assertSame('0.00', $detalhe['valor_bruto']);
        $this->assertSame('0.00', $detalhe['cpv']);
        $this->assertSame('0.00', $detalhe['receita_liquida']);
        $this->assertSame(['em' => '2026-12-10', 'por' => 'Bruno Costa', 'anulacao_id' => $anulacao->id], $detalhe['anulada']);
        $this->assertCount(2, $detalhe['correcoes'], 'a correção e a anulação');
        [$correcao, $ultima] = $detalhe['correcoes'];
        $this->assertFalse($correcao['anulacao']);
        $this->assertTrue($ultima['anulacao']);
        $this->assertSame('Bruno Costa', $ultima['por']);
        $this->assertSame('4310.55', $ultima['valor_bruto_antes']);
        $this->assertSame('0.00', $ultima['valor_bruto_depois']);
        $this->assertSame([$a, $b], array_column($ultima['animais_que_sairam'], 'id'), 'os animais voltam ao rebanho: saem da venda');
        $this->assertSame(['no_rebanho', 'no_rebanho'], array_column(array_column($ultima['animais_que_sairam'], 'situacao'), 'tipo'));

        // O detalhe da versão de antes sabe da anulação, para o site abrir a aba Versões.
        $antes = $this->auth()->getJson("/api/vendas/{$corrigida->id}?fazenda_id={$this->fazenda}")->assertOk()->json('venda');
        $this->assertSame($anulacao->id, $antes['anulada']['anulacao_id']);
        $this->assertSame($anulacao->id, $antes['substituida_por_id']);
        $this->assertFalse($antes['anulacao']);
    }

    public function test_a_venda_anulada_nao_tem_obrigacao_e_nenhum_leitor_de_venda_quebra(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $animal = $this->animal(930.60);
        $original = $this->vender([$animal->id], 3150.25, '2026-11-28', 'venda-sem-obrigacao');

        Carbon::setTestNow('2026-12-10 15:00:00');
        $this->auth()->postJson("/api/vendas/{$original->id}/anular", ['chave_idempotencia' => 'anula-sem-obrigacao'])->assertStatus(201);
        $anulacao = Venda::where('anulacao', true)->sole();
        $this->assertSame(0, DB::table('obrigacoes_financeiras')->where('venda_id', $anulacao->id)->count(), 'a anulação não tem obrigação');

        $this->assertCount(1, $this->lerVendas());
        $this->auth()->getJson("/api/vendas/{$anulacao->id}?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('venda.origem.canal', 'direta');
        $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->assertOk();
        $this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}")->assertOk();
        // Pagos e recebidos: a versão atual é a anulação, sem parcela. Fecha com a Carteira, que voltou a zero.
        $this->auth()->getJson("/api/pagos-e-recebidos?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('itens', [])->assertJsonPath('total_recebido', '0.00');
        // O preço médio do mercado lê só as versões com animal: a anulação não entra.
        Fazenda::whereKey($this->fazenda)->update(['estado' => 'SP']);
        Feature::for(Fazenda::find($this->fazenda))->activate(IntelligenciaMercadoService::FEATURE);
        $this->assertSame([], app(IntelligenciaMercadoService::class)->cotacoesRealizadas($this->usuarioId, $this->fazenda));
    }

    public function test_a_venda_da_troca_desfeita_mostra_desfeita_em_por_na_lista_e_no_detalhe(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $entregue = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1850.40, 'status' => 'ativo']);
        $p = $this->parcela($fazenda, 'a_pagar', 2600.90, 'Touro Brahman');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $entregue->id, 'valor_animal' => 2350.15, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $vivaDaFazenda = Venda::where('fazenda_id', $fazenda)->where('chave_idempotencia', "forma-pagamento-{$p->id}:especie")->sole();
        $antes = $this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas.0');
        $this->assertNull($antes['desfeita'], 'viva: sem desfeita');
        $this->assertSame('pagamento_em_animal', $antes['canal']);

        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-troca-leitor'])->assertStatus(201);

        $lista = $this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas');
        $this->assertCount(1, $lista);
        $this->assertSame($vivaDaFazenda->id, $lista[0]['id']);
        $this->assertSame(['em' => '2026-12-08', 'por' => 'Dono'], $lista[0]['desfeita']);
        $this->assertNull($lista[0]['anulada']);
        $detalhe = $this->como($token)->getJson("/api/vendas/{$vivaDaFazenda->id}?fazenda_id={$fazenda}")->assertOk()->json('venda');
        $this->assertSame(['em' => '2026-12-08', 'por' => 'Dono'], $detalhe['desfeita']);
        $this->assertNull($detalhe['anulada']);
    }

    // ---------------------------------------------------------------- parcelas

    public function test_a_parcela_traz_o_numero_do_pagamento_e_os_pagamentos_desfeitos_na_lista_e_no_pagos_e_recebidos(): void
    {
        Carbon::setTestNow('2026-12-05 15:00:00');
        [$fazenda, , $token] = $this->fazendaComDono('ana@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 4750.35, '2ª parcela');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();

        Carbon::setTestNow('2026-12-06 15:00:00');
        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-leitor-1'])->assertStatus(201);

        // Desfeita: volta a pendente, e a linha diz o pagamento que foi desfeito (a frase da DE9 o site monta).
        $pendente = collect($this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}")->assertOk()->json('formas_pagamento'))->firstWhere('id', $p->id);
        $this->assertNull($pendente['pago_em']);
        $this->assertSame(1, $pendente['numero_pagamento']);
        $this->assertNull($pendente['cancelada_em']);
        $this->assertSame([['ocorrencia' => 1, 'pago_em' => '2026-12-05', 'valor_em_reais' => '4750.35', 'em' => '2026-12-06', 'por' => 'Dono']], $pendente['pagamentos_desfeitos']);
        $this->como($token)->getJson("/api/pagos-e-recebidos?fazenda_id={$fazenda}")->assertOk()->assertJsonPath('itens', []);

        // Paga de novo (o 2º pagamento): o histórico do 1º fica na linha.
        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $paga = collect($this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}")->json('formas_pagamento'))->firstWhere('id', $p->id);
        $this->assertSame(2, $paga['numero_pagamento']);
        $this->assertCount(1, $paga['pagamentos_desfeitos']);

        $item = $this->como($token)->getJson("/api/pagos-e-recebidos?fazenda_id={$fazenda}")->assertOk()->json('itens.0');
        $this->assertSame($p->id, $item['forma_pagamento_id']);
        $this->assertSame('2026-12-07', $item['data']);
        $this->assertSame(2, $item['numero_pagamento']);
        $this->assertNull($item['cancelada_em']);
        $this->assertSame([['ocorrencia' => 1, 'pago_em' => '2026-12-05', 'valor_em_reais' => '4750.35', 'em' => '2026-12-06', 'por' => 'Dono']], $item['pagamentos_desfeitos']);

        // Desfeito o 2º: as duas ocorrências, em ordem.
        Carbon::setTestNow('2026-12-09 15:00:00');
        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-leitor-2'])->assertStatus(201);
        $duas = collect($this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}")->json('formas_pagamento'))->firstWhere('id', $p->id)['pagamentos_desfeitos'];
        $this->assertSame([1, 2], array_column($duas, 'ocorrencia'));
        $this->assertSame(['2026-12-05', '2026-12-07'], array_column($duas, 'pago_em'));
        $this->assertSame(['2026-12-06', '2026-12-09'], array_column($duas, 'em'));
    }

    public function test_a_parcela_cancelada_traz_cancelada_em_e_a_conta_que_volta_traz_a_origem_compra_desfeita(): void
    {
        Carbon::setTestNow('2026-12-04 15:00:00');
        $c = $this->comprarGarrotesParcelados('2026-12-03', 'compra-parcelada-leitor');

        Carbon::setTestNow('2026-12-08 15:00:00');
        $this->desfazerCompra($c['compra'], 'desfaz-parcelada-leitor')->assertStatus(201);

        $formas = collect($this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}")->assertOk()->json('formas_pagamento'));
        foreach ([$c['parcelas'][1], $c['parcelas'][2]] as $id) {
            $parcela = $formas->firstWhere('id', $id);
            $this->assertNotNull($parcela['cancelada_em'], "a parcela {$id} foi cancelada");
            $this->assertNull($parcela['pago_em']);
            $this->assertSame([], $parcela['pagamentos_desfeitos'], 'cancelada não é pagamento desfeito');
            $this->assertTrue($parcela['origem']['desfeita'], 'a compra de origem foi desfeita');
        }
        $entrada = $formas->firstWhere('id', $c['parcelas'][0]);
        $this->assertNull($entrada['cancelada_em']);
        $this->assertSame(1, $entrada['numero_pagamento']);

        // O Pagos e recebidos: a entrada paga (de uma compra desfeita) e a volta do dinheiro, com a origem `compra_desfeita`.
        $itens = collect($this->auth()->getJson("/api/pagos-e-recebidos?fazenda_id={$this->fazenda}")->assertOk()->json('itens'));
        $this->assertCount(2, $itens);
        $saiu = $itens->firstWhere('direcao', 'pago');
        $this->assertSame('compra', $saiu['origem']['tipo']);
        $this->assertTrue($saiu['origem']['desfeita']);
        $voltou = $itens->firstWhere('direcao', 'recebido');
        $this->assertSame('6000.00', $voltou['valor']);
        $this->assertSame('2026-12-03', $voltou['data'], 'volta na data da compra');
        $this->assertEquals(['tipo' => 'compra_desfeita', 'id' => $c['compra'], 'outra_parte' => 'Agropecuária Boa Vista', 'corrigida' => false, 'desfeita' => false, 'animais' => 5, 'animal_ids' => $c['animais']], $voltou['origem']);
    }

    // ---------------------------------------------------------------- ficha do animal

    public function test_a_ficha_mostra_a_compra_desfeita_e_a_venda_anulada_no_historico_do_animal(): void
    {
        Carbon::setTestNow('2026-12-04 15:00:00');
        $c = $this->comprarGarrotes('2026-12-03', 'compra-da-ficha');
        $vendido = $this->animal(1210.30, ['sexo' => 'macho', 'categoria' => 'jovem']);
        $venda = $this->vender([$vendido->id], 3470.15, '2026-12-01', 'venda-da-ficha');

        Carbon::setTestNow('2026-12-07 15:00:00');
        $this->desfazerCompra($c['compra'], 'desfaz-da-ficha')->assertStatus(201);
        Carbon::setTestNow('2026-12-09 15:00:00');
        $this->auth()->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anula-da-ficha'])->assertStatus(201);
        $anulacao = Venda::where('anulacao', true)->sole();

        $daCompra = $this->auth()->getJson("/api/animais/{$c['animais'][0]}?fazenda_id={$this->fazenda}")->assertOk()->json('historico');
        $this->assertSame([['data' => '2026-12-07', 'tipo' => 'compra_desfeita', 'compra_id' => $c['compra'], 'por' => 'Bruno Costa', 'fazenda' => null]], $daCompra);

        $doVendido = $this->auth()->getJson("/api/animais/{$vendido->id}?fazenda_id={$this->fazenda}")->assertOk()->json('historico');
        $this->assertSame([['data' => '2026-12-09', 'tipo' => 'venda_anulada', 'venda_id' => $venda->id, 'anulacao_id' => $anulacao->id, 'por' => 'Bruno Costa', 'fazenda' => null]], $doVendido);

        $semNada = $this->animal(800.10);
        $this->assertSame([], $this->auth()->getJson("/api/animais/{$semNada->id}?fazenda_id={$this->fazenda}")->json('historico'));
    }

    // ---------------------------------------------------------------- reprodução e leite desfeitos (pacote 2b, DE21)

    /** DE21 (DC1 = B): as quatro listas mantêm o registro desfeito com `desfeita {em, por}` e o outro com nulo. */
    public function test_as_quatro_listas_trazem_desfeita_com_o_dia_e_quem_desfez(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $vaca = $this->vaca(4123.0);
        $rufiao = $this->rufiao(8123.0);
        $cioFeito = $this->cio($vaca->id, $rufiao->id, '2026-11-10', 'lista-cio-1');
        $cioMantido = $this->cio($vaca->id, $rufiao->id, '2026-11-12', 'lista-cio-2');
        $exameFeito = $this->exame($vaca->id, '2026-12-01', 'lista-exame-1');
        $exameMantido = $this->exame($vaca->id, '2026-12-02', 'lista-exame-2', 'negativo');
        $protocoloFeito = $this->protocolo([$vaca->id], '2026-11-01', 'lista-protocolo-1');
        $protocoloMantido = $this->protocolo([$vaca->id], '2026-11-02', 'lista-protocolo-2');
        $leiteFeito = $this->leite($vaca->id, '2026-12-03', 18.4, 6.7, 'lista-leite-1');
        $leiteMantido = $this->leite(null, '2026-12-04', 91.3, 30.2, 'lista-leite-2');
        $this->desfazerPelaRota('marcacoes-cio', $cioFeito->id, 'des-lista-1')->assertStatus(201);
        $this->desfazerPelaRota('confirmacoes-prenhez', $exameFeito->id, 'des-lista-2')->assertStatus(201);
        $this->desfazerPelaRota('protocolos-reprodutivos', $protocoloFeito->id, 'des-lista-3')->assertStatus(201);
        $this->desfazerPelaRota('producoes-leiteiras', $leiteFeito->id, 'des-lista-4')->assertStatus(201);
        $esperada = ['em' => '2026-12-08', 'por' => 'Bruno Costa'];

        foreach ([
            ['marcacoes-cio', 'marcacoes', $cioFeito->id, $cioMantido->id],
            ['confirmacoes-prenhez', 'confirmacoes', $exameFeito->id, $exameMantido->id],
            ['protocolos-reprodutivos', 'protocolos', $protocoloFeito->id, $protocoloMantido->id],
            ['producoes-leiteiras', 'producoes', $leiteFeito->id, $leiteMantido->id],
        ] as [$rota, $chave, $desfeito, $mantido]) {
            $lista = collect($this->auth()->getJson("/api/{$rota}?fazenda_id={$this->fazenda}")->assertOk()->json($chave))->keyBy('id');
            $this->assertSame($esperada, $lista[$desfeito]['desfeita'], $rota);
            $this->assertNull($lista[$mantido]['desfeita'], $rota);
        }
    }

    /** DE21 (LC2.7): o exame desfeito não é contado pelo parto; o parto marca o exame positivo anterior não desfeito. */
    public function test_o_parto_marca_o_exame_anterior_nao_desfeito(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $vaca = $this->vaca(4234.0);
        $antigo = $this->exame($vaca->id, '2026-04-01', 'parto-exame-1');
        $recente = $this->exame($vaca->id, '2026-04-20', 'parto-exame-2');
        app(NascimentoService::class)->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $vaca->id, 'sexo' => 'femea', 'raca' => 'Nelore']], '2026-12-02', 'parto-da-vaca');
        $partos = fn () => collect($this->auth()->getJson("/api/confirmacoes-prenhez?fazenda_id={$this->fazenda}")->assertOk()->json('confirmacoes'))->pluck('parto_registrado_em', 'id')->sortKeys();
        $this->assertSame([$antigo->id => null, $recente->id => '2026-12-02'], $partos()->all());

        $this->desfazerPelaRota('confirmacoes-prenhez', $recente->id, 'parto-desfaz')->assertStatus(201);

        $this->assertSame([$antigo->id => '2026-12-02', $recente->id => null], $partos()->all());
    }

    // ---------------------------------------------------------------- etapa fechada pela saída (E4-A1.10, ponto 3)

    public function test_a_etapa_fechada_pela_saida_nao_entra_na_base_do_parto_nem_na_ficha(): void
    {
        Carbon::setTestNow('2026-12-10 15:00:00');
        $vaca = $this->animal(2875.0, ['sexo' => 'femea', 'categoria' => 'adulto']);
        $rufiao = $this->animal(4200.0, ['sexo' => 'macho', 'categoria' => 'adulto']);
        MarcacaoCio::create(['fazenda_id' => $this->fazenda, 'vaca_id' => $vaca->id, 'rufiao_id' => $rufiao->id, 'data_marcacao' => '2026-11-20 08:00:00', 'chave_idempotencia' => 'cio-da-mimosa']);
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], '2026-12-01 08:00:00', 'protocolo-da-mimosa')['protocolo']->id;
        $this->vender([$vaca->id], 4960.0, '2026-12-05', 'venda-da-mimosa');
        $fechadas = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->pluck('tipo')->sort()->values()->all();
        $this->assertSame(['prostaglandina', 'retirada_ia'], $fechadas, 'a venda fechou as duas etapas que faltavam');

        // O exame é de 04/12, antes da saída: a base é o cio, nunca a retirada do protocolo (que não foi feita).
        $confirmacao = app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'positivo', 'ultrassom', '2026-12-04', 'prenhez-da-mimosa')['confirmacao'];
        $this->assertSame('cio', $confirmacao->base_parto);
        $this->assertSame('2026-11-20', $confirmacao->data_base_parto->format('Y-m-d'));

        // A ficha lista só a etapa feita (o implante, do dia do início); as fechadas pela saída ficam de fora.
        $historico = $this->auth()->getJson("/api/animais/{$vaca->id}?fazenda_id={$this->fazenda}")->assertOk()->json('historico');
        $protocolos = array_values(array_filter($historico, fn ($i) => $i['tipo'] === 'protocolo'));
        $this->assertCount(1, $protocolos);
        $this->assertSame('implante', $protocolos[0]['etapa']);
        $this->assertSame('2026-12-01', $protocolos[0]['data']);
    }
}
