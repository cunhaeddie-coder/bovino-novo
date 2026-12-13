<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fornecedor;
use App\Models\Lancamento;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.08, LC12): todo emissor de `forma_pagamento_liquidada` leva o pagamento no payload
 * (`numero_pagamento`, `pago_em`, `valor_em_reais`). Assim a varredura atrasada lança o pagamento que o evento conta
 * mesmo quando a parcela já foi desfeita antes de a Carteira processar a liquidação. Controle negativo: o evento no
 * formato antigo, sem o pagamento, lê a parcela desfeita e perde o lançamento.
 */
class LiquidacaoAtrasadaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function desfazer(string $token, int $formaId)
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/desfazer-pagamento", ['chave_idempotencia' => 'desfaz-'.$formaId]);
    }

    private function conferirCarteira(int $formaId, string $dia, float $valor, string $tipoDoPagamento): void
    {
        app(OutboxService::class)->processarPendentes();

        $lancamentos = Lancamento::where('forma_pagamento_id', $formaId)->orderBy('id')->get();
        $this->assertSame(["forma-pagamento-{$formaId}", "forma-pagamento-{$formaId}:desfeito"], $lancamentos->pluck('chave_idempotencia')->all());
        $this->assertSame([$tipoDoPagamento, $tipoDoPagamento === 'saida' ? 'entrada' : 'saida'], $lancamentos->pluck('tipo')->all());
        $this->assertSame([$dia, $dia], $lancamentos->map(fn ($l) => $l->data_lancamento->toDateString())->all(), 'o pagamento e o contrário na data do pagamento');
        $this->assertEqualsWithDelta($valor, (float) $lancamentos[0]->valor, 0.001);
        $this->assertEqualsWithDelta($valor, (float) $lancamentos[1]->valor, 0.001);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(0, EventoDominio::where('status_consequencia', '!=', 'concluido')->count(), 'nenhum evento preso ou com erro');
    }

    public function test_a_compra_a_vista_desfeita_antes_de_a_carteira_processar_a_liquidacao(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $fornecedor = Fornecedor::create(['nome' => 'Agropecuária Vale', 'fazenda_dona_id' => $fazenda])->id;
        $this->como($token)->postJson('/api/compras', [
            'fazenda_id' => $fazenda, 'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-05', 'chave_idempotencia' => 'compra-vista-atrasada',
            'grupos' => [
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '3140.20'],
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2875.45'],
            ],
        ])->assertStatus(201);
        $vista = DB::table('formas_pagamento')->where('nome', 'à vista')->sole();
        $this->assertSame(1, (int) $vista->numero_pagamento);

        $this->desfazer($token, $vista->id)->assertStatus(201);

        $this->conferirCarteira($vista->id, '2026-12-05', 6015.65, 'saida');
    }

    public function test_a_venda_a_vista_desfeita_antes_de_a_carteira_processar_a_liquidacao(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900.10, 'status' => 'ativo']);
        $this->como($token)->postJson('/api/vendas', [
            'fazenda_id' => $fazenda, 'animal_ids' => [$animal->id], 'valor_bruto' => 4321.90, 'data_venda' => '2026-12-06 10:00:00', 'chave_idempotencia' => 'venda-vista-atrasada',
        ])->assertStatus(201);
        $vista = DB::table('formas_pagamento')->where('nome', 'à vista')->sole();

        $this->desfazer($token, $vista->id)->assertStatus(201);

        $this->conferirCarteira($vista->id, '2026-12-06', 4321.90, 'entrada');
    }

    public function test_controle_negativo_o_evento_no_formato_antigo_perde_o_lancamento_da_parcela_desfeita(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 1510.75, 'Sal');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk();
        $this->desfazer($token, $p->id)->assertStatus(201);
        // Troca o evento da liquidação pelo formato antigo, sem o pagamento.
        $evento = EventoDominio::where('tipo', 'forma_pagamento_liquidada')->sole();
        $evento->update(['payload' => ['tipo' => 'forma_pagamento_liquidada', 'forma_pagamento_id' => $p->id, 'obrigacao_financeira_id' => $p->obrigacao_financeira_id, 'fazenda_id' => $fazenda]]);

        app(OutboxService::class)->processarPendentes();

        // Sem o pagamento no evento, a parcela desfeita não tem dia nem valor: o lançamento do pagamento se perde (o banco
        // recusa a linha e o consumidor trata como reprocessamento), e o contrário não tem o que espelhar.
        $this->assertSame(0, Lancamento::where('forma_pagamento_id', $p->id)->count(), 'com o formato novo seriam dois lançamentos');
    }
}
