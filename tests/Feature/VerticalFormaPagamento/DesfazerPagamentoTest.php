<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.02), DE9 e DF2: desfazer o pagamento de uma parcela
 * em dinheiro e em arroba, a pagar e a receber. A parcela volta a pendente com o
 * mesmo valor e vencimento; a Carteira recebe o lançamento contrário na mesma
 * conta e na data do pagamento; pagar de novo lança com a chave `:pagamento-2`
 * e desfazer de novo, com `:pagamento-2:desfeito`.
 *
 * O relógio nasce em 07/12/2026 (noite de Brasília, PreparaTroca): o pagamento é
 * de 07/12 e o desfazer é feito depois, para a data do lançamento contrário
 * (a do pagamento) nunca coincidir com o dia do clique.
 */
class DesfazerPagamentoTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private const TIPO_NO_REGISTRO = 'pagamento';

    /** LC11: todo desfazer leva a chave do cliente; quem não passa uma ganha uma nova a cada pedido. */
    private function desfazer(string $token, int $formaId, array $corpo = [])
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/desfazer-pagamento", $corpo + ['chave_idempotencia' => 'desfaz-'.uniqid()]);
    }

    /** @return Collection<int, Lancamento> */
    private function lancamentosDa(FormaPagamento $p)
    {
        app(OutboxService::class)->processarPendentes();

        return Lancamento::where('forma_pagamento_id', $p->id)->orderBy('id')->get();
    }

    public function test_a_pagar_em_dinheiro_a_parcela_volta_a_pendente_e_a_carteira_recebe_o_contrario_na_data_do_pagamento(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 4750.35, '2ª parcela');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->assertEqualsWithDelta(-4750.35, $this->saldoDaCarteira(), 0.001);
        $original = Lancamento::where('forma_pagamento_id', $p->id)->sole();
        $this->assertSame("forma-pagamento-{$p->id}", $original->chave_idempotencia);
        $diaDoPagamento = $this->hoje();
        // O dia da fazenda: 07/12 no relógio do teste, 08/12 na rodada das 00h30 da CI. Compara-se com ele, nunca com uma data escrita.

        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $resposta = $this->desfazer($token, $p->id, ['motivo' => 'O banco devolveu a transferência', 'chave_idempotencia' => 'pedido-desfaz-1'])->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('desfazer.chave_idempotencia', 'pedido-desfaz-1');
        $resposta->assertJsonPath('forma_pagamento.id', $p->id);

        $p->refresh();
        $this->assertNull($p->pago_em);
        $this->assertNull($p->meio_liquidacao);
        $this->assertNull($p->valor_liquidado_reais);
        $this->assertEqualsWithDelta(4750.35, (float) $p->valor, 0.001);
        $this->assertSame('2026-02-10', $p->vencimento->toDateString());
        $this->assertSame(1, (int) $p->numero_pagamento, 'foi paga uma vez');
        $this->assertNull($p->cancelada_em);

        $lancamentos = $this->lancamentosDa($p);
        $this->assertCount(2, $lancamentos);
        $this->assertEquals($original->fresh()->getAttributes(), $lancamentos[0]->getAttributes(), 'o lançamento original não muda');
        $contrario = $lancamentos[1];
        $this->assertSame("forma-pagamento-{$p->id}:desfeito", $contrario->chave_idempotencia);
        $this->assertSame($original->conta_id, $contrario->conta_id);
        $this->assertSame('entrada', $contrario->tipo, 'a saída de 4.750,35 é desfeita por uma entrada');
        $this->assertEqualsWithDelta(4750.35, (float) $contrario->valor, 0.001);
        $this->assertSame($diaDoPagamento, $contrario->data_lancamento->toDateString(), 'na data do pagamento, não na do desfazer (10/12)');
        $this->assertSame('automatico', $contrario->origem);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);

        $registro = DB::table('desfazeres')->where('tipo', self::TIPO_NO_REGISTRO)->where('registro_id', $p->id)->sole();
        $this->assertSame(1, (int) $registro->ocorrencia);
        $this->assertSame($fazenda, (int) $registro->fazenda_id);
        $this->assertSame($usuario, (int) $registro->usuario_id);
        $this->assertSame('O banco devolveu a transferência', $registro->motivo);
        $this->assertSame('pedido-desfaz-1', $registro->chave_idempotencia, 'a linha guarda a chave do pedido (LC11); a derivada fica no evento e no lançamento');
        $detalhe = json_decode($registro->detalhe, true);
        $this->assertSame($diaDoPagamento, $detalhe['pago_em']);
        $this->assertEqualsWithDelta(4750.35, (float) $detalhe['valor_em_reais'], 0.001);

        $evento = EventoDominio::where('tipo', 'forma_pagamento_desfeita')->sole();
        $this->assertSame($fazenda, $evento->fazenda_id);
        $this->assertSame($p->id, $evento->payload['forma_pagamento_id']);
        $this->assertSame(1, $evento->payload['numero_pagamento']);
        $this->assertSame($diaDoPagamento, $evento->payload['pago_em']);
        $this->assertEqualsWithDelta(4750.35, (float) $evento->payload['valor_em_reais'], 0.001);
        $this->assertSame((int) $registro->id, $evento->payload['desfazer_id']);
        $this->assertSame("forma-pagamento-{$p->id}:desfeito:evento", $evento->chave_idempotencia);
    }

    public function test_o_reenvio_com_a_mesma_chave_devolve_200_e_nada_novo(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 1810.90, 'Cocho');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $primeira = $this->desfazer($token, $p->id, ['chave_idempotencia' => 'pedido-unico'])->assertStatus(201);
        $this->lancamentosDa($p);
        $antes = [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()];

        $segunda = $this->desfazer($token, $p->id, ['chave_idempotencia' => 'pedido-unico'])->assertStatus(200);

        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($primeira->json('desfazer.id'), $segunda->json('desfazer.id'));
        $this->lancamentosDa($p);
        $this->assertSame($antes, [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()]);
    }

    public function test_sem_a_chave_do_cliente_o_desfazer_e_recusado_sem_efeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 1320.55, 'Arame');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();

        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", [])->assertStatus(422);
        $this->como($token)->postJson("/api/formas-pagamento/{$p->id}/desfazer-pagamento", ['motivo' => 'Sem chave'])->assertStatus(422);

        $this->assertNotNull($p->fresh()->pago_em);
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(0, EventoDominio::where('tipo', 'forma_pagamento_desfeita')->count());
    }

    public function test_o_reenvio_atrasado_depois_do_pagamento_2_devolve_200_e_o_pagamento_2_continua(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 2650.75, 'Silo');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->desfazer($token, $p->id, ['chave_idempotencia' => 'pedido-atrasado'])->assertStatus(201);
        $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'UTC'));
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->lancamentosDa($p);
        $antes = [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()];

        $atrasado = $this->desfazer($token, $p->id, ['chave_idempotencia' => 'pedido-atrasado'])->assertStatus(200);

        $atrasado->assertJsonPath('reenvio_detectado', true);
        $p->refresh();
        $this->assertNotNull($p->pago_em, 'o pagamento 2 continua');
        $this->assertSame('2026-12-11', $p->pago_em->toDateString());
        $this->assertSame(2, (int) $p->numero_pagamento);
        $this->lancamentosDa($p);
        $this->assertSame($antes, [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()]);
    }

    public function test_a_chave_de_outro_desfazer_nao_serve_para_este(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $a = $this->parcela($fazenda, 'a_pagar', 710.20, 'Sementes');
        $b = $this->parcela($fazenda, 'a_pagar', 833.65, 'Adubo');
        $this->liquidar($token, $a->id, ['meio' => 'dinheiro'])->assertOk();
        $this->liquidar($token, $b->id, ['meio' => 'dinheiro'])->assertOk();
        $this->desfazer($token, $a->id, ['chave_idempotencia' => 'chave-do-a'])->assertStatus(201);

        $this->desfazer($token, $b->id, ['chave_idempotencia' => 'chave-do-a'])->assertStatus(422);

        $this->assertNotNull($b->fresh()->pago_em);
        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    public function test_a_receber_em_dinheiro_o_contrario_e_uma_saida_na_data_do_recebimento(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3012.80, 'Venda de bezerros');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $diaDoRecebimento = $this->hoje();
        $this->assertEqualsWithDelta(3012.80, $this->saldoDaCarteira(), 0.001);

        $this->travelTo(Carbon::parse('2026-12-09 13:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);

        $lancamentos = $this->lancamentosDa($p);
        $this->assertCount(2, $lancamentos);
        $this->assertSame('entrada', $lancamentos[0]->tipo);
        $this->assertSame('saida', $lancamentos[1]->tipo);
        $this->assertEqualsWithDelta(3012.80, (float) $lancamentos[1]->valor, 0.001);
        $this->assertSame($diaDoRecebimento, $lancamentos[1]->data_lancamento->toDateString());
        $this->assertSame("forma-pagamento-{$p->id}:desfeito", $lancamentos[1]->chave_idempotencia);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $this->assertNull($p->fresh()->pago_em);
    }

    public function test_em_arroba_a_parcela_volta_pendente_em_arroba_sem_a_cotacao(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 6.5, 'Arrendamento', 'arroba', totalConta: 2500);
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro', 'cotacao_arroba' => 312.40])->assertOk();
        $this->assertEqualsWithDelta(-2030.60, $this->saldoDaCarteira(), 0.001, '6,5 arrobas a R$ 312,40');

        $this->desfazer($token, $p->id)->assertStatus(201);

        $p->refresh();
        $this->assertSame('arroba', $p->unidade);
        $this->assertEqualsWithDelta(6.5, (float) $p->valor, 0.001);
        $this->assertNull($p->pago_em);
        $this->assertNull($p->cotacao_arroba_na_liquidacao);
        $this->assertNull($p->valor_liquidado_reais);
        $lancamentos = $this->lancamentosDa($p);
        $this->assertCount(2, $lancamentos);
        $this->assertSame('entrada', $lancamentos[1]->tipo);
        $this->assertEqualsWithDelta(2030.60, (float) $lancamentos[1]->valor, 0.001, 'o valor em reais do pagamento desfeito, pela cotação dele');
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $detalhe = json_decode(DB::table('desfazeres')->where('registro_id', $p->id)->sole()->detalhe, true);
        $this->assertEqualsWithDelta(312.40, (float) $detalhe['cotacao_arroba'], 0.001);
    }

    public function test_pagar_de_novo_lanca_com_a_chave_pagamento_2_e_desfazer_de_novo_com_pagamento_2_desfeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 5.0, 'Arrendamento', 'arroba', totalConta: 2500);
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro', 'cotacao_arroba' => 300.10])->assertOk();
        $this->assertSame(1, (int) $p->fresh()->numero_pagamento);
        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->travelTo(Carbon::parse('2026-12-12 14:00:00', 'UTC'));
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro', 'cotacao_arroba' => 318.70])->assertOk();

        $p->refresh();
        $this->assertSame(2, (int) $p->numero_pagamento);
        $this->assertSame('2026-12-12', $p->pago_em->toDateString());
        $this->assertEqualsWithDelta(1593.50, (float) $p->valor_liquidado_reais, 0.001);
        $lancamentos = $this->lancamentosDa($p);
        $this->assertSame(
            ["forma-pagamento-{$p->id}", "forma-pagamento-{$p->id}:desfeito", "forma-pagamento-{$p->id}:pagamento-2"],
            $lancamentos->pluck('chave_idempotencia')->all()
        );
        $this->assertEqualsWithDelta(1593.50, (float) $lancamentos[2]->valor, 0.001, 'o pagamento novo lança o valor novo');
        $this->assertSame('saida', $lancamentos[2]->tipo);
        $this->assertSame('2026-12-12', $lancamentos[2]->data_lancamento->toDateString());
        $this->assertEqualsWithDelta(-1593.50, $this->saldoDaCarteira(), 0.001);

        $this->travelTo(Carbon::parse('2026-12-13 14:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);

        $lancamentos = $this->lancamentosDa($p);
        $this->assertSame(
            ["forma-pagamento-{$p->id}", "forma-pagamento-{$p->id}:desfeito", "forma-pagamento-{$p->id}:pagamento-2", "forma-pagamento-{$p->id}:pagamento-2:desfeito"],
            $lancamentos->pluck('chave_idempotencia')->all()
        );
        $this->assertSame('entrada', $lancamentos[3]->tipo);
        $this->assertEqualsWithDelta(1593.50, (float) $lancamentos[3]->valor, 0.001);
        $this->assertSame('2026-12-12', $lancamentos[3]->data_lancamento->toDateString(), 'a data do segundo pagamento, não a do primeiro');
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(2, (int) $p->fresh()->numero_pagamento);

        $this->assertSame([1, 2], DB::table('desfazeres')->where('tipo', self::TIPO_NO_REGISTRO)->where('registro_id', $p->id)->orderBy('ocorrencia')->pluck('ocorrencia')->map(fn ($o) => (int) $o)->all());
        $detalhe2 = json_decode(DB::table('desfazeres')->where('registro_id', $p->id)->where('ocorrencia', 2)->sole()->detalhe, true);
        $this->assertEqualsWithDelta(318.70, (float) $detalhe2['cotacao_arroba'], 0.001);
    }

    public function test_desfazer_de_novo_sem_pagar_de_novo_e_recusado_sem_efeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 880.15, 'Sal mineral');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->lancamentosDa($p);
        $antes = [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()];

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertSame('Este pagamento já foi desfeito em '.Carbon::now('America/Sao_Paulo')->format('d/m/Y').'.', $r->json('mensagem'));
        $this->lancamentosDa($p);
        $this->assertSame($antes, [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()]);
        $this->assertSame(1, (int) $p->fresh()->numero_pagamento);
    }

    public function test_parcela_nunca_paga_nao_se_desfaz(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 410.25, 'Frete');

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertSame('Esta parcela ainda não foi paga: não há pagamento para desfazer.', $r->json('mensagem'));
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(0, EventoDominio::where('tipo', 'forma_pagamento_desfeita')->count());
        $this->assertSame(0, (int) $p->fresh()->numero_pagamento);
    }

    public function test_pagamento_desfeito_aparece_em_pendentes_de_novo(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 1234.56, 'Veterinário');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}&status=pendente")->assertOk()->assertJsonCount(0, 'formas_pagamento');

        $this->desfazer($token, $p->id)->assertStatus(201);

        $pendentes = $this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}&status=pendente")->assertOk();
        $this->assertSame([$p->id], collect($pendentes->json('formas_pagamento'))->pluck('id')->all());
        $this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}&status=pago")->assertOk()->assertJsonCount(0, 'formas_pagamento');
    }

    public function test_parcela_de_outra_fazenda_e_recusada_sem_efeito(): void
    {
        [$fazendaA, , $tokenA] = $this->fazendaComDono('a@x.com');
        [, , $tokenB] = $this->fazendaComDono('b@x.com');
        $p = $this->parcela($fazendaA, 'a_pagar', 770.45, 'Ração');
        $this->liquidar($tokenA, $p->id, ['meio' => 'dinheiro'])->assertOk();

        $this->desfazer($tokenB, $p->id)->assertStatus(422);

        $this->assertNotNull($p->fresh()->pago_em);
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame(0, EventoDominio::where('tipo', 'forma_pagamento_desfeita')->count());
    }

    /** Marca a operação da parcela como desfeita, como se o desfazer dela tivesse rodado (a parcela paga na data continua paga). */
    private function desfazerAOperacao(FormaPagamento $p, int $usuario, string $tipo, int $registroId): Desfazer
    {
        return Desfazer::create([
            'fazenda_id' => $p->obrigacaoFinanceira->fazenda_id, 'tipo' => $tipo, 'registro_id' => $registroId, 'ocorrencia' => 1,
            'usuario_id' => $usuario, 'detalhe' => [], 'chave_idempotencia' => 'operacao-'.uniqid(),
        ]);
    }

    public function test_a_parcela_de_compra_desfeita_nao_tem_o_pagamento_desfeito(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 1990.45, 'Entrada do gado');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $compraId = (int) $p->fresh()->obrigacaoFinanceira->compra_id;
        $this->desfazerAOperacao($p->fresh(), $usuario, 'compra', $compraId);
        $dia = Carbon::now('America/Sao_Paulo')->format('d/m/Y');
        $antes = [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()];

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertSame("Esta parcela é da compra #{$compraId}, desfeita em {$dia}: o pagamento dela não se desfaz.", $r->json('mensagem'));
        $this->assertNotNull($p->fresh()->pago_em);
        $this->assertSame($antes, [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()]);
    }

    public function test_a_parcela_de_venda_desfeita_nao_tem_o_pagamento_desfeito(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 2345.60, 'Entrada da venda');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $vendaId = (int) $p->fresh()->obrigacaoFinanceira->venda_id;
        $this->desfazerAOperacao($p->fresh(), $usuario, 'venda', $vendaId);
        $dia = Carbon::now('America/Sao_Paulo')->format('d/m/Y');

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertSame("Esta parcela é da venda #{$vendaId}, desfeita em {$dia}: o pagamento dela não se desfaz.", $r->json('mensagem'));
        $this->assertNotNull($p->fresh()->pago_em);
    }

    public function test_a_volta_do_dinheiro_de_um_desfazer_nao_se_desfaz(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 905.10, 'Compra de bezerros');
        $desfazer = $this->desfazerAOperacao($p, $usuario, 'compra', (int) $p->obrigacaoFinanceira->compra_id);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'desfazer_id' => $desfazer->id, 'direcao' => 'a_receber', 'valor' => 777.35]);
        $volta = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'à vista', 'unidade' => 'dinheiro', 'valor' => 777.35,
            'data' => '2026-12-07', 'vencimento' => '2026-12-07', 'pago_em' => '2026-12-07', 'valor_liquidado_reais' => 777.35,
        ]);
        $this->assertSame(1, (int) $volta->numero_pagamento, 'a parcela criada já paga conta como paga uma vez');

        $r = $this->desfazer($token, $volta->id)->assertStatus(422);

        $this->assertSame('Esta parcela é a volta do dinheiro de um desfazer e não se desfaz.', $r->json('mensagem'));
        $this->assertNotNull($volta->fresh()->pago_em);
        $this->assertSame(1, DB::table('desfazeres')->count());
    }
}
