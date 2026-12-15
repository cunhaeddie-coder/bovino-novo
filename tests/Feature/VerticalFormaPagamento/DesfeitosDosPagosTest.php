<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\DesfazerCompraInsumoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * E4-A2c.01 (DE22, item 2, FG5 = A): `GET /api/pagos-e-recebidos` passa a trazer `desfeitos`, uma linha por fato em que o
 * dinheiro se moveu e depois se desfez: o pagamento desfeito (também o da cascata da troca), a venda anulada com recebido,
 * a compra de animais e a compra de insumo desfeitas com pago. `itens` e os totais não mudam. Valores diferentes (R3).
 */
class DesfeitosDosPagosTest extends TestCase
{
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

    /** 15h UTC = 12h em Brasília: o dia da fazenda é o mesmo de UTC. */
    private function dia(string $dia): void
    {
        Carbon::setTestNow("{$dia} 15:00:00");
    }

    private function resposta(?string $token = null, ?int $fazenda = null): array
    {
        $url = '/api/pagos-e-recebidos?fazenda_id='.($fazenda ?? $this->fazenda);

        return ($token === null ? $this->auth() : $this->como($token))->getJson($url)->assertOk()->json();
    }

    private function desfazerPagamento(int $forma, string $chave, ?string $token = null)
    {
        return ($token === null ? $this->auth() : $this->como($token))->postJson("/api/formas-pagamento/{$forma}/desfazer-pagamento", ['chave_idempotencia' => $chave])->assertStatus(201);
    }

    /** @return array<string, mixed> a linha de `desfeitos` de uma chave */
    private function linha(array $desfeitos, string $chave): array
    {
        $achadas = array_values(array_filter($desfeitos, fn ($d) => $d['chave'] === $chave));
        $this->assertCount(1, $achadas, "a linha {$chave}");

        return $achadas[0];
    }

    /** Monta o cenário todo e devolve os ids. @return array<string, mixed> */
    private function cenario(): array
    {
        $c = [];

        // 1. A compra de animais desfeita: duas parcelas pagas no dia da compra (6.000,00 e 4.180,50) e uma pendente (4.069,50).
        $this->dia('2026-12-02');
        $itens = array_map(fn (string $preco) => ['valor' => (float) $preco, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore'], $this->precos);
        $compra = app(CompraService::class)->registrar($this->usuarioId, $this->fazenda, $this->fornecedor, $itens, '2026-12-01', 'des-compra', [
            ['nome' => 'Entrada', 'valor' => 6000, 'pago' => true],
            ['nome' => '2ª parcela', 'valor' => 4180.50, 'pago' => true],
            ['nome' => '3ª parcela', 'valor' => 4069.50, 'vencimento' => '2026-12-28'],
        ])['compra'];
        $c['compra'] = (int) $compra->id;
        $c['animais_da_compra'] = $this->animaisDaCompra($c['compra']);

        // 2. A compra de insumo desfeita (6 x 52,40 = 314,40).
        $insumo = app(CompraInsumoService::class)->registrar($this->usuarioId, $this->fazenda, $this->fornecedor, [
            ['insumo_novo' => ['nome' => 'Vermífugo', 'unidade' => 'frasco'], 'quantidade' => 6, 'valor_unitario' => 52.40],
        ], '2026-12-02', 'des-insumo')['compra'];

        // 3. A venda anulada: 2.718,30 e 1.500,45 recebidas no dia da venda, e 2.261,25 a receber.
        $a = $this->animal(612.40)->id;
        $b = $this->animal(845.15)->id;
        $d = $this->animal(1033.70)->id;
        $c['animais_da_venda'] = [$a, $b, $d];
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$d, $a, $b], 6480.00, '2026-11-28 10:00:00', 'des-venda', [
            ['nome' => 'Entrada', 'valor' => 2718.30, 'vencimento' => '2026-11-28', 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '2ª parcela', 'valor' => 1500.45, 'vencimento' => '2026-11-28', 'pago' => true, 'meio' => 'dinheiro'],
            ['nome' => '3ª parcela', 'valor' => 2261.25, 'vencimento' => '2027-01-10', 'pago' => false],
        ])['venda'];
        $c['venda'] = (int) $venda->id;

        // Fica de fora: a venda anulada sem nada recebido.
        $e = $this->animal(701.25)->id;
        $semRecebido = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$e], 2290.80, '2026-11-29 10:00:00', 'des-venda-sem', [
            ['nome' => 'Parcela única', 'valor' => 2290.80, 'vencimento' => '2027-01-15', 'pago' => false],
        ])['venda'];

        // 4. O frete pago em 03/12 e desfeito em 06/12: volta a Pendentes.
        $ordem = OrdemFrete::create(['fazenda_id' => $this->fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => 'des-frete']);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'ordem_frete_id' => $ordem->id, 'direcao' => 'a_pagar', 'valor' => 618.45]);
        $frete = FormaPagamento::create(['obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Frete #12', 'unidade' => 'dinheiro', 'valor' => 618.45, 'data' => '2026-12-01', 'vencimento' => '2026-12-03']);
        $c['frete'] = (int) $frete->id;

        // 5. A parcela paga em 03/12, desfeita em 04/12 e paga de novo em 07/12.
        $reparcela = $this->parcela($this->fazenda, 'a_pagar', 4750.35, 'Salário');
        $c['reparcela'] = (int) $reparcela->id;

        // 6. O pagamento com animal, com a diferença paga na hora (cascata), pago em 05/12 e desfeito em 09/12.
        $entregue = $this->animal(1800.20);
        $troca = $this->parcela($this->fazenda, 'a_pagar', 1250.45, 'Touro Brahman');
        $c['troca'] = (int) $troca->id;

        // 7. Fica de fora: o desfazer de um registro de saúde.
        $this->comprarVacina('des-vacina');
        $evento = $this->vacinar([$this->animal(955.80)->id], '2026-12-03', 'des-vacina-evento');

        // ---- a linha do tempo
        $this->dia('2026-12-03');
        $this->liquidar($this->token, $c['frete'], ['meio' => 'dinheiro'])->assertOk();
        $this->liquidar($this->token, $c['reparcela'], ['meio' => 'dinheiro'])->assertOk();

        $this->dia('2026-12-04');
        $this->desfazerPagamento($c['reparcela'], 'des-reparcela-1');

        $this->dia('2026-12-05');
        $this->liquidar($this->token, $c['troca'], ['meio' => 'especie', 'animal_id' => $entregue->id, 'valor_animal' => 1700.75, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $this->desfazerCompra($c['compra'], 'des-compra-desfaz')->assertStatus(201);

        $this->dia('2026-12-06');
        $this->desfazerPagamento($c['frete'], 'des-frete-desfaz');
        app(DesfazerCompraInsumoService::class)->desfazer($this->usuarioId, $this->fazenda, $insumo->id, 'des-insumo-desfaz');
        $this->auth()->postJson("/api/eventos-saude/{$evento}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'des-saude-desfaz'])->assertStatus(201);

        $this->dia('2026-12-07');
        $this->liquidar($this->token, $c['reparcela'], ['meio' => 'dinheiro'])->assertOk();

        $this->dia('2026-12-08');
        $this->auth()->postJson("/api/vendas/{$c['venda']}/anular", ['chave_idempotencia' => 'des-venda-anula'])->assertStatus(201);
        $this->auth()->postJson("/api/vendas/{$semRecebido->id}/anular", ['chave_idempotencia' => 'des-venda-sem-anula'])->assertStatus(201);

        $this->dia('2026-12-09');
        $this->desfazerPagamento($c['troca'], 'des-troca-desfaz');

        return $c;
    }

    private function animal(float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    public function test_cada_fato_desfeito_vira_uma_linha_com_o_que_o_site_precisa(): void
    {
        $c = $this->cenario();
        $desfeitos = $this->resposta()['desfeitos'];

        $desfazerDe = fn (int $forma, int $ocorrencia = 1) => (int) Desfazer::where('tipo', 'pagamento')->where('registro_id', $forma)->where('ocorrencia', $ocorrencia)->value('id');

        // A compra de animais: soma das duas pagas, a volta, o dia e o nome de quem desfez.
        $compra = $this->linha($desfeitos, "compra-{$c['compra']}");
        $this->assertSame('compra', $compra['tipo']);
        $this->assertSame('2026-12-01', $compra['data']);
        $this->assertSame('10180.50', $compra['valor']);
        $this->assertSame('pago', $compra['direcao']);
        $this->assertNull($compra['nome']);
        $this->assertSame(['em' => '2026-12-05', 'por' => 'Bruno Costa'], $compra['desfeito']);
        $this->assertSame(['valor' => '10180.50', 'data' => '2026-12-01'], $compra['voltou']);
        $this->assertNull($compra['voltou_a_pendentes']);
        $this->assertSame('compra', $compra['origem']['tipo']);
        $this->assertSame($c['animais_da_compra'], $compra['origem']['animal_ids']);

        // A compra de insumo.
        $desfeitaId = DB::table('compras_insumo_desfeitas')->value('compra_insumo_id');
        $insumo = $this->linha($desfeitos, "compra-insumo-{$desfeitaId}");
        $this->assertSame('compra_insumo', $insumo['tipo']);
        $this->assertSame('2026-12-02', $insumo['data']);
        $this->assertSame('314.40', $insumo['valor']);
        $this->assertSame('pago', $insumo['direcao']);
        $this->assertSame(['em' => '2026-12-06', 'por' => 'Bruno Costa'], $insumo['desfeito']);
        $this->assertSame(['valor' => '314.40', 'data' => '2026-12-02'], $insumo['voltou']);
        $this->assertNull($insumo['origem']['animal_ids']);

        // A venda anulada: só as duas recebidas; a venda original (a versão anulada) dá a chave e a origem.
        $venda = $this->linha($desfeitos, "venda-{$c['venda']}");
        $this->assertSame('venda', $venda['tipo']);
        $this->assertSame('2026-11-28', $venda['data']);
        $this->assertSame('4218.75', $venda['valor']);
        $this->assertSame('recebido', $venda['direcao']);
        $this->assertNull($venda['nome']);
        $this->assertSame(['em' => '2026-12-08', 'por' => 'Bruno Costa'], $venda['desfeito']);
        $this->assertNull($venda['voltou']);
        $this->assertSame('venda', $venda['origem']['tipo']);
        $this->assertSame($c['animais_da_venda'], $venda['origem']['animal_ids']);

        // O frete: pago em 03/12, desfeito em 06/12 e de volta a Pendentes.
        $frete = $this->linha($desfeitos, 'pagamento-'.$desfazerDe($c['frete']));
        $this->assertSame('pagamento', $frete['tipo']);
        $this->assertSame('2026-12-03', $frete['data']);
        $this->assertSame('618.45', $frete['valor']);
        $this->assertSame('pago', $frete['direcao']);
        $this->assertSame('Frete #12', $frete['nome']);
        $this->assertSame(['em' => '2026-12-06', 'por' => 'Bruno Costa'], $frete['desfeito']);
        $this->assertNull($frete['voltou']);
        $this->assertTrue($frete['voltou_a_pendentes']);
        $this->assertSame('frete', $frete['origem']['tipo']);
        $this->assertNull($frete['origem']['animal_ids']);

        // A parcela paga, desfeita e paga de novo: o desfazer fica, e ela já não está pendente.
        $de = $this->linha($desfeitos, 'pagamento-'.$desfazerDe($c['reparcela']));
        $this->assertSame('2026-12-03', $de['data']);
        $this->assertSame('4750.35', $de['valor']);
        $this->assertSame('Salário', $de['nome']);
        $this->assertSame(['em' => '2026-12-04', 'por' => 'Bruno Costa'], $de['desfeito']);
        $this->assertFalse($de['voltou_a_pendentes']);
        $this->assertCount(1, array_filter($this->resposta()['itens'], fn ($i) => $i['forma_pagamento_id'] === $c['reparcela']), 'paga de novo: está em itens');

        // A cascata: o pagamento da troca (1.250,45) e a diferença paga na hora (1.700,75 - 1.250,45 = 450,30), as duas desfeitas em 09/12.
        $dia9 = array_values(array_filter($desfeitos, fn ($d) => $d['desfeito']['em'] === '2026-12-09'));
        $this->assertGreaterThanOrEqual(2, count($dia9), 'o pagamento e a diferença');
        $cascataP = $this->linha($desfeitos, 'pagamento-'.$desfazerDe($c['troca']));
        $this->assertSame('1250.45', $cascataP['valor']);
        $this->assertSame('pago', $cascataP['direcao']);
        $this->assertSame('Touro Brahman', $cascataP['nome']);
        $this->assertSame('2026-12-05', $cascataP['data']);
        $this->assertTrue($cascataP['voltou_a_pendentes']);
        $diferenca = collect($dia9)->firstWhere('valor', '450.30');
        $this->assertNotNull($diferenca, 'a diferença paga na hora também aparece');
        $this->assertSame('recebido', $diferenca['direcao']);
        $this->assertSame('pagamento', $diferenca['tipo']);
        $this->assertFalse($diferenca['voltou_a_pendentes'], 'a diferença ficou cancelada, não pendente');
        $this->assertSame(['em' => '2026-12-09', 'por' => 'Bruno Costa'], $diferenca['desfeito']);
        foreach ($dia9 as $linha) {
            $this->assertSame('2026-12-05', $linha['data']);
        }
    }

    public function test_so_entra_o_que_moveu_dinheiro_e_a_ordem_e_da_data_mais_nova_para_a_mais_antiga(): void
    {
        $this->cenario();
        $desfeitos = $this->resposta()['desfeitos'];
        $chaves = array_column($desfeitos, 'chave');

        $this->assertCount(count($chaves), array_unique($chaves), 'a chave é única');
        $this->assertNotContains('venda-'.DB::table('vendas')->where('chave_idempotencia', 'des-venda-sem')->value('id'), $chaves, 'a venda anulada sem recebido fica de fora');
        $this->assertEmpty(array_filter($chaves, fn ($k) => str_starts_with($k, 'evento')), 'o desfazer de saúde fica de fora');
        $this->assertSame(1, Desfazer::where('tipo', 'evento_saude')->count(), 'o desfazer de saúde existe, só não entra');

        // Compra sem nada pago: fica de fora (outra compra, só com parcela pendente, desfeita).
        $this->dia('2026-12-10');
        $semPago = app(CompraService::class)->registrar($this->usuarioId, $this->fazenda, $this->fornecedor, [['valor' => 1900.0, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore']], '2026-12-10', 'des-compra-sem', [
            ['nome' => 'Parcela única', 'valor' => 1900, 'vencimento' => '2027-01-10'],
        ])['compra'];
        $this->desfazerCompra($semPago->id, 'des-compra-sem-desfaz')->assertStatus(201);
        $depois = array_column($this->resposta()['desfeitos'], 'chave');
        $this->assertNotContains("compra-{$semPago->id}", $depois);
        $this->assertSame($chaves, $depois, 'nada novo entrou');

        // A ordem: data da mais nova para a mais antiga; no mesmo dia, o desfeito mais novo primeiro.
        $esperado = $desfeitos;
        usort($esperado, fn ($a, $b) => [$b['data'], $b['desfeito']['em']] <=> [$a['data'], $a['desfeito']['em']]);
        $this->assertSame(array_column($esperado, 'data'), array_column($desfeitos, 'data'));
        $this->assertSame(array_column($esperado, 'desfeito'), array_column($desfeitos, 'desfeito'));
        $this->assertSame('2026-12-05', $desfeitos[0]['data']);
        $this->assertSame('2026-11-28', end($desfeitos)['data']);
        $dia3 = array_values(array_filter($desfeitos, fn ($d) => $d['data'] === '2026-12-03'));
        $this->assertSame(['2026-12-06', '2026-12-04'], array_column(array_column($dia3, 'desfeito'), 'em'), 'o frete (desfeito em 06/12) antes da parcela (04/12)');
    }

    public function test_os_itens_e_os_totais_continuam_os_de_antes(): void
    {
        $c = $this->cenario();
        $r = $this->resposta();

        // A compra desfeita e a volta dela continuam em itens (o site tira dali), a venda anulada não está (não é a versão atual).
        $itens = collect($r['itens']);
        $this->assertEqualsWithDelta(6000.00, (float) $itens->firstWhere('nome', 'Entrada')['valor'], 0.001);
        $voltou = $itens->first(fn ($i) => $i['origem']['tipo'] === 'compra_desfeita');
        $this->assertSame('10180.50', $voltou['valor']);
        $this->assertSame($c['animais_da_compra'], $voltou['origem']['animal_ids']);
        $this->assertNull($itens->first(fn ($i) => $i['origem']['tipo'] === 'venda'), 'a venda anulada não é a versão atual');

        $pago = round($itens->where('direcao', 'pago')->sum(fn ($i) => (float) $i['valor']), 2);
        $recebido = round($itens->where('direcao', 'recebido')->sum(fn ($i) => (float) $i['valor']), 2);
        $this->assertSame(number_format($pago, 2, '.', ''), $r['total_pago']);
        $this->assertSame(number_format($recebido, 2, '.', ''), $r['total_recebido']);
        // A mesma conta, escrita à mão: entrada e 2ª parcela da compra, o insumo e o salário pago de novo (o frete e a troca voltaram a pendentes).
        $this->assertSame('15625.25', $r['total_pago'], '6.000,00 + 4.180,50 + 314,40 + 4.750,35 + 380,00 (a vacina)');
        $this->assertSame('10494.90', $r['total_recebido'], 'a volta da compra (10.180,50) e a do insumo (314,40)');
    }

    public function test_a_outra_fazenda_nao_ve_o_desfeito_da_primeira_e_a_primeira_nao_ve_o_dela(): void
    {
        $this->cenario();
        $antes = array_column($this->resposta()['desfeitos'], 'chave');

        $this->dia('2026-12-02');
        [$outra, , $token] = $this->fazendaComDono('beto@x.com');
        $p = $this->parcela($outra, 'a_receber', 777.30, 'Venda viva');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->dia('2026-12-04');
        $this->desfazerPagamento($p->id, 'des-outra', $token);

        $dela = $this->resposta($token, $outra)['desfeitos'];
        $this->assertCount(1, $dela);
        $this->assertSame('777.30', $dela[0]['valor']);
        $this->assertSame('recebido', $dela[0]['direcao']);
        $this->assertSame($antes, array_column($this->resposta()['desfeitos'], 'chave'), 'a primeira não mudou');
    }

    public function test_sem_desfeitos_a_lista_vem_vazia(): void
    {
        $this->resposta();
        $this->assertSame([], $this->resposta()['desfeitos']);
    }
}
