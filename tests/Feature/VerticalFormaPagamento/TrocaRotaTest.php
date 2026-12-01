<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 1d, casos 15 a 18 da DA32: o contrato da rota
 * POST /api/formas-pagamento/{id}/liquidar com o valor do animal, o acerto e
 * o vencimento da diferença; o reenvio; as recusas sem efeito; e a
 * compatibilidade com o pagamento da 1b (sem os campos novos).
 */
class TrocaRotaTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    public function test_caso15_contrato_da_resposta_animal_vale_mais_acertada_agora(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $r = $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $dif = $this->diferencaDe($p);
        $r->assertJsonPath('ja_liquidada', false)
            ->assertJsonPath('forma_pagamento.id', $p->id)
            ->assertJsonPath('forma_pagamento.meio_liquidacao', 'especie')
            ->assertJsonPath('forma_pagamento.animal_id', $animal->id)
            ->assertJsonPath('forma_pagamento.valor', '1250.00')
            ->assertJsonPath('forma_pagamento.valor_liquidado_reais', '1250.00')
            ->assertJsonPath('forma_pagamento.valor_troca', '2480.00')
            ->assertJsonPath('forma_pagamento.diferenca_de_forma_pagamento_id', null)
            ->assertJsonPath('troca.valor_animal', '2480.00')
            ->assertJsonPath('troca.valor_quitado', '1250.00')
            ->assertJsonPath('troca.venda_id', $this->vendaDaTroca($p)->id)
            ->assertJsonPath('troca.compra_id', null)
            ->assertJsonPath('troca.diferenca.forma_pagamento_id', $dif->id)
            ->assertJsonPath('troca.diferenca.nome', 'Diferença da troca: Frete #7')
            ->assertJsonPath('troca.diferenca.direcao', 'a_receber')
            ->assertJsonPath('troca.diferenca.valor', '1230.00')
            ->assertJsonPath('troca.diferenca.vencimento', $this->hoje())
            ->assertJsonPath('troca.diferenca.pago_em', $this->hoje());
    }

    public function test_caso15_contrato_da_resposta_animal_vale_menos_em_aberto(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2640);
        $p = $this->parcela($fazenda, 'a_pagar', 3180, 'Parcela do pasto');

        $r = $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2960.00,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-28',
        ])->assertOk();

        $r->assertJsonPath('forma_pagamento.valor', '2960.00')
            ->assertJsonPath('forma_pagamento.valor_troca', '2960.00')
            ->assertJsonPath('troca.valor_animal', '2960.00')
            ->assertJsonPath('troca.valor_quitado', '2960.00')
            ->assertJsonPath('troca.venda_id', $this->vendaDaTroca($p)->id)
            ->assertJsonPath('troca.diferenca.forma_pagamento_id', $this->diferencaDe($p)->id)
            ->assertJsonPath('troca.diferenca.direcao', 'a_pagar')
            ->assertJsonPath('troca.diferenca.valor', '220.00')
            ->assertJsonPath('troca.diferenca.vencimento', '2026-12-28')
            ->assertJsonPath('troca.diferenca.pago_em', null);
    }

    public function test_caso15_contrato_da_resposta_receber_animal_que_vale_mais(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3180, 'Venda a prazo');

        $r = $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3420.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $r->assertJsonPath('troca.venda_id', null)
            ->assertJsonPath('troca.compra_id', $this->compraDaTroca($p)->id)
            ->assertJsonPath('troca.valor_animal', '3420.00')
            ->assertJsonPath('troca.valor_quitado', '3180.00')
            ->assertJsonPath('troca.diferenca.direcao', 'a_pagar')
            ->assertJsonPath('troca.diferenca.valor', '240.00')
            ->assertJsonPath('troca.diferenca.pago_em', $this->hoje());
    }

    public function test_caso15_em_dinheiro_a_troca_e_nula(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 2750, 'Parcela');

        $this->liquidar($token, $p->id, ['meio' => 'dinheiro'])->assertOk()
            ->assertJsonPath('troca', null)
            ->assertJsonPath('forma_pagamento.valor_troca', null);
    }

    public function test_caso16_reenvio_da_mesma_requisicao_responde_ja_liquidada_com_a_mesma_troca(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');
        $corpo = ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'];

        $primeira = $this->liquidar($token, $p->id, $corpo)->assertOk()->assertJsonPath('ja_liquidada', false);
        $segunda = $this->liquidar($token, $p->id, $corpo)->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertSame($primeira->json('troca'), $segunda->json('troca'));
        $this->assertSame(1, Venda::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame(1, FormaPagamento::whereNotNull('diferenca_de_forma_pagamento_id')->count());
        $this->assertEqualsWithDelta(1230.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_caso16_reenvio_com_outro_valor_e_outro_acerto_nada_muda(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $outro = $this->animal($fazenda, 900);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $primeira = $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $segunda = $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $outro->id, 'valor_animal' => 1100.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2027-01-10',
        ])->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertSame($primeira->json('troca'), $segunda->json('troca'));
        $this->assertSame('ativo', $outro->fresh()->status);
        $this->assertEqualsWithDelta(2480.00, (float) $p->fresh()->valor_troca, 0.001);
        $this->assertEqualsWithDelta(1250.00, (float) $p->fresh()->valor, 0.001);
        $this->assertSame(1, Venda::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame(1, FormaPagamento::whereNotNull('diferenca_de_forma_pagamento_id')->count());
        $this->assertSame(0, FormaPagamentoHistorico::where('forma_pagamento_id', $p->id)->count());
    }

    public function test_caso16_reenvio_do_recebimento_devolve_a_compra_e_a_diferenca_gravadas(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 1310, 'Venda de novilhas');
        $corpo = ['meio' => 'especie', 'valor_animal' => 1125.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-18'];

        $primeira = $this->liquidar($token, $p->id, $corpo)->assertOk();
        $segunda = $this->liquidar($token, $p->id, $corpo)->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertSame($primeira->json('troca'), $segunda->json('troca'));
        $this->assertNotNull($segunda->json('troca.compra_id'));
        $this->assertSame(1, Compra::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame(1, Animal::where('fazenda_id', $fazenda)->count());
        $this->assertSame(1, FormaPagamento::whereNotNull('diferenca_de_forma_pagamento_id')->count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function recusas(): array
    {
        return [
            'valor do animal em dinheiro' => [['meio' => 'dinheiro', 'valor_animal' => 2480.00]],
            'acerto em dinheiro' => [['meio' => 'dinheiro', 'acerto_diferenca' => 'dinheiro']],
            'vencimento da diferença em dinheiro' => [['meio' => 'dinheiro', 'vencimento_diferenca' => '2026-12-20']],
            'valor do animal sem meio' => [['valor_animal' => 2480.00]],
            'valor zero' => [['meio' => 'especie', 'valor_animal' => 0]],
            'valor negativo' => [['meio' => 'especie', 'valor_animal' => -5, 'acerto_diferenca' => 'dinheiro']],
            'valor com 3 casas' => [['meio' => 'especie', 'valor_animal' => 2480.005, 'acerto_diferenca' => 'dinheiro']],
            'valor que não é número' => [['meio' => 'especie', 'valor_animal' => 'abc']],
            'diferença sem acerto (animal vale mais)' => [['meio' => 'especie', 'valor_animal' => 2480.00]],
            'diferença sem acerto (animal vale menos)' => [['meio' => 'especie', 'valor_animal' => 900.00]],
            'acerto sem diferença' => [['meio' => 'especie', 'valor_animal' => 1250.00, 'acerto_diferenca' => 'dinheiro']],
            'acerto sem valor do animal' => [['meio' => 'especie', 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20']],
            'aberto sem vencimento' => [['meio' => 'especie', 'valor_animal' => 2480.00, 'acerto_diferenca' => 'aberto']],
            'dinheiro com vencimento' => [['meio' => 'especie', 'valor_animal' => 2480.00, 'acerto_diferenca' => 'dinheiro', 'vencimento_diferenca' => '2026-12-20']],
            'acerto fora da lista' => [['meio' => 'especie', 'valor_animal' => 2480.00, 'acerto_diferenca' => 'cheque']],
            'vencimento fora do formato' => [['meio' => 'especie', 'valor_animal' => 2480.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '20/12/2026']],
        ];
    }

    #[DataProvider('recusas')]
    public function test_caso17_recusa_a_pagar_sem_efeito(array $corpo): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');
        $formas = FormaPagamento::count();
        if (($corpo['meio'] ?? null) === 'especie') {
            $corpo['animal_id'] = $animal->id;
        }

        $this->liquidar($token, $p->id, $corpo)->assertStatus(422);

        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertNull($p->fresh()->pago_em);
        $this->assertNull($p->fresh()->valor_troca);
        $this->assertEqualsWithDelta(1250.00, (float) $p->fresh()->valor, 0.001);
        $this->assertSame(0, Venda::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame($formas, FormaPagamento::count(), 'nenhuma parcela nova');
        $this->assertSame(0, FormaPagamentoHistorico::count());
    }

    public function test_caso17_recusa_a_receber_sem_efeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3180, 'Venda a prazo');
        $formas = FormaPagamento::count();

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3420.00])->assertStatus(422);
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3420.00, 'acerto_diferenca' => 'aberto'])->assertStatus(422);
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3180.00, 'acerto_diferenca' => 'dinheiro'])->assertStatus(422);

        $this->assertNull($p->fresh()->pago_em);
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, Compra::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame($formas, FormaPagamento::count());
    }

    public function test_caso17_a_recusa_traz_a_mensagem_com_os_valores(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 2000);
        $p = $this->parcela($fazenda, 'a_pagar', 1250, 'Frete #7');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.00])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'O animal vale R$ 2.480,00 e a parcela R$ 1.250,00: diga se a diferença de R$ 1.230,00 é acertada agora em dinheiro ou fica em aberto.');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1250.00, 'acerto_diferenca' => 'dinheiro'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'O animal vale o mesmo que a parcela: não há diferença para acertar.');
        $this->liquidar($token, $p->id, ['meio' => 'dinheiro', 'valor_animal' => 2480.00])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Valor do animal e diferença só existem em liquidação com animal (meio=especie).');
    }

    public function test_caso18_sem_os_campos_novos_a_liquidacao_com_animal_da_1b_funciona_igual(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1900);
        $p = $this->parcela($fazenda, 'a_pagar', 2750, 'Parcela');

        $r = $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();

        $this->assertEqualsWithDelta(2750.00, (float) $this->vendaDaTroca($p)->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(2750.00, (float) $p->fresh()->valor_troca, 0.001);
        $r->assertJsonPath('troca.valor_animal', '2750.00')->assertJsonPath('troca.diferenca', null);
        $this->assertNull($this->diferencaDe($p));
    }

    public function test_caso18_sem_os_campos_novos_o_recebimento_da_1b_funciona_igual(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3180, 'Venda a prazo');

        $this->liquidar($token, $p->id, ['meio' => 'especie'])->assertOk();

        $this->assertEqualsWithDelta(3180.00, (float) $this->compraDaTroca($p)->valor_total, 0.001);
        $this->assertEqualsWithDelta(3180.00, (float) Animal::findOrFail($p->fresh()->animal_id)->custo_aquisicao, 0.001);
        $this->assertNull($this->diferencaDe($p));
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }
}
