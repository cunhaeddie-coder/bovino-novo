<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Lancamento;
use App\Services\OutboxService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.02), INV-056 com a frase nova de 08/12/2026: cada
 * pagamento de uma parcela gera no máximo um lançamento, e cada pagamento
 * desfeito gera exatamente um lançamento contrário, na mesma conta e na data do
 * pagamento. O título passa a "cada pagamento de uma FormaPagamento gera no
 * máximo 1 Lançamento": a parcela desfeita pode ser paga de novo.
 */
class LancamentoContrarioTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function desfazer(string $token, int $formaId)
    {
        // LC11: a chave do cliente é obrigatória em todo desfazer.
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-'.$formaId.'-'.uniqid()]);
    }

    private function processar(): void
    {
        app(OutboxService::class)->processarPendentes();
    }

    public function test_reprocessar_os_eventos_nao_duplica_nem_o_lancamento_nem_o_contrario(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 2210.40, 'Cerca');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->processar();
        $this->processar();
        $this->assertSame(1, Lancamento::where('forma_pagamento_id', $p->id)->count(), 'um pagamento, no máximo um lançamento');

        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->processar();
        $this->processar();
        DB::table('eventos_dominio')->update(['status_consequencia' => 'pendente']);
        $this->processar();

        $this->assertSame(2, Lancamento::where('forma_pagamento_id', $p->id)->count(), 'um pagamento desfeito, exatamente um contrário');
        $this->assertSame(1, Lancamento::where('forma_pagamento_id', $p->id)->where('chave_idempotencia', "forma-pagamento-{$p->id}:desfeito")->count());
    }

    public function test_o_banco_nao_aceita_um_segundo_contrario_do_mesmo_pagamento(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 1420.65, 'Leite');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->processar();
        $contrario = Lancamento::where('chave_idempotencia', "forma-pagamento-{$p->id}:desfeito")->sole();

        $this->expectException(QueryException::class);
        Lancamento::create([
            'conta_id' => $contrario->conta_id, 'tipo' => 'saida', 'valor' => 1420.65, 'data_lancamento' => $contrario->data_lancamento,
            'descricao' => 'segundo contrário', 'origem' => 'automatico', 'forma_pagamento_id' => $p->id,
            'chave_idempotencia' => "forma-pagamento-{$p->id}:desfeito",
        ]);
    }

    public function test_dois_ciclos_pagar_e_desfazer_dao_dois_pagamentos_e_dois_contrarios_na_mesma_conta(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 3333.30, 'Trator');
        $dias = [$this->hoje(), '2026-12-11'];

        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->travelTo(Carbon::parse('2026-12-09 14:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->travelTo(Carbon::parse('2026-12-11 14:00:00', 'UTC'));
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->travelTo(Carbon::parse('2026-12-14 14:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->processar();

        $lancamentos = Lancamento::where('forma_pagamento_id', $p->id)->orderBy('id')->get();
        $this->assertCount(4, $lancamentos);
        $this->assertCount(1, $lancamentos->pluck('conta_id')->unique(), 'tudo na mesma conta');
        $pagamentos = $lancamentos->where('tipo', 'saida');
        $contrarios = $lancamentos->where('tipo', 'entrada');
        $this->assertCount(2, $pagamentos);
        $this->assertCount(2, $contrarios);
        $this->assertSame($dias, $pagamentos->map(fn ($l) => $l->data_lancamento->toDateString())->values()->all());
        $this->assertSame($dias, $contrarios->map(fn ($l) => $l->data_lancamento->toDateString())->values()->all(), 'cada contrário na data do pagamento que ele desfaz');
        $this->assertSame(2, DB::table('desfazeres')->where('registro_id', $p->id)->count());
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_o_dia_do_dinheiro_fica_certo_na_carteira_mesmo_desfeito_depois(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 905.75, 'Vacina');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $diaDoPagamento = $this->hoje();
        $this->travelTo(Carbon::parse('2026-12-13 14:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->processar();

        $porDia = Lancamento::all()->groupBy(fn ($l) => $l->data_lancamento->toDateString())
            ->map(fn ($dia) => round((float) $dia->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor), 2));

        $this->assertSame([$diaDoPagamento => 0.0], $porDia->all(), 'o dia do pagamento fecha em zero e o dia 13/12 não aparece');
    }
}
