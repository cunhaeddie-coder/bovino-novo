<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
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

    private function desfazer(string $token, int $formaId, array $corpo = [])
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/desfazer-pagamento", $corpo);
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
        $this->assertSame('2026-12-07', $diaDoPagamento);

        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->desfazer($token, $p->id, ['motivo' => 'O banco devolveu a transferência'])->assertStatus(201);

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
        $this->assertSame("forma-pagamento-{$p->id}:desfeito", $registro->chave_idempotencia);
        $detalhe = json_decode($registro->detalhe, true);
        $this->assertSame($diaDoPagamento, $detalhe['pago_em']);
        $this->assertEqualsWithDelta(4750.35, (float) $detalhe['valor_em_reais'], 0.001);

        $evento = EventoDominio::where('tipo', 'forma_pagamento_desfeita')->sole();
        $this->assertSame($fazenda, $evento->fazenda_id);
        $this->assertSame($p->id, $evento->payload['forma_pagamento_id']);
    }

    public function test_a_receber_em_dinheiro_o_contrario_e_uma_saida_na_data_do_recebimento(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3012.80, 'Venda de bezerros');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->assertEqualsWithDelta(3012.80, $this->saldoDaCarteira(), 0.001);

        $this->travelTo(Carbon::parse('2026-12-09 13:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);

        $lancamentos = $this->lancamentosDa($p);
        $this->assertCount(2, $lancamentos);
        $this->assertSame('entrada', $lancamentos[0]->tipo);
        $this->assertSame('saida', $lancamentos[1]->tipo);
        $this->assertEqualsWithDelta(3012.80, (float) $lancamentos[1]->valor, 0.001);
        $this->assertSame('2026-12-07', $lancamentos[1]->data_lancamento->toDateString());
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

        $this->desfazer($token, $p->id)->assertStatus(422);

        $this->lancamentosDa($p);
        $this->assertSame($antes, [Lancamento::count(), DB::table('desfazeres')->count(), EventoDominio::count()]);
        $this->assertSame(1, (int) $p->fresh()->numero_pagamento);
    }

    public function test_parcela_nunca_paga_nao_se_desfaz(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 410.25, 'Frete');

        $this->desfazer($token, $p->id)->assertStatus(422);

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
}
