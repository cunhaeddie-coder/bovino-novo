<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\FormaPagamento;
use App\Models\Lancamento;
use App\Models\Pesagem;
use App\Models\Piquete;
use App\Models\Venda;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\NascimentoService;
use App\Services\OutboxService;
use App\Services\ProtocoloReprodutivoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (E4-A1.02), DE9 e DF3: desfazer o pagamento feito com
 * animal, tudo numa transação. A parcela volta a pendente; o animal entregue
 * volta a `ativo` e ao último piquete (com a recusa do piquete arquivado, DAp13)
 * e a venda dele fica desfeita; a diferença tem o pagamento desfeito e fica
 * cancelada; o animal recebido é recusado se teve fato depois (DE5) e senão
 * fica `desfeito` (DE4). A venda da troca, paga de novo, continua reconhecida
 * como troca (DA19, DA30).
 */
class DesfazerPagamentoComAnimalTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo, ?int $piquete = null): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'piquete_id' => $piquete]);
    }

    private function piquete(int $fazenda, string $nome): Piquete
    {
        return Piquete::create(['fazenda_id' => $fazenda, 'nome' => $nome, 'dias_descanso' => 30]);
    }

    /** LC11: todo desfazer leva a chave do cliente; quem não passa uma ganha uma nova a cada pedido. */
    private function desfazer(string $token, int $formaId, array $corpo = [])
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/desfazer-pagamento", $corpo + ['chave_idempotencia' => 'desfaz-'.uniqid()]);
    }

    private function efeitos(): array
    {
        return [
            Lancamento::count(), DB::table('desfazeres')->count(), Venda::count(), FormaPagamento::count(),
            Animal::orderBy('id')->get()->map(fn ($a) => [$a->id, $a->status, $a->piquete_id])->all(),
            EventoDominio::where('tipo', 'forma_pagamento_desfeita')->count(),
        ];
    }

    /** O saldo de uma parcela e dos lançamentos que ela gerou: a Carteira no fim do dia é a soma. */
    private function lancamentoDe(FormaPagamento $f, string $sufixo = '')
    {
        return Lancamento::where('chave_idempotencia', "forma-pagamento-{$f->id}{$sufixo}")->first();
    }

    public function test_a_pagar_o_animal_volta_ao_ultimo_piquete_e_a_diferenca_e_desfeita_e_cancelada(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $piquete = $this->piquete($fazenda, 'Sede');
        $animal = $this->animal($fazenda, 2000.30, $piquete->id);
        $p = $this->parcela($fazenda, 'a_pagar', 1250.45, 'Frete #7');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 2480.20, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $diaDoPagamento = $this->hoje();
        $venda = $this->vendaDaTroca($p);
        $dif = $this->diferencaDe($p);
        $troca = $this->obrigacaoDaVenda($venda)->formasPagamento()->where('nome', 'Troca: Frete #7')->sole();
        $this->assertEqualsWithDelta(1229.75, $this->saldoDaCarteira(), 0.001);
        $this->assertSame('vendido', $animal->fresh()->status);
        $vendaAntes = $venda->fresh()->getAttributes();

        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);

        $p->refresh();
        $this->assertNull($p->pago_em);
        $this->assertNull($p->animal_id);
        $this->assertNull($p->valor_troca);
        $this->assertNull($p->meio_liquidacao);
        $this->assertEqualsWithDelta(1250.45, (float) $p->valor, 0.001);
        $this->assertSame('2026-02-10', $p->vencimento->toDateString());

        $animal->refresh();
        $this->assertSame('ativo', $animal->status);
        $this->assertSame($piquete->id, $animal->piquete_id, 'o último piquete');
        $this->assertNull($animal->data_saida);

        $this->assertEquals($vendaAntes, $venda->fresh()->getAttributes(), 'a venda não muda (INV-026): o desfazer é um fato novo');
        $registroDaVenda = DB::table('desfazeres')->where('tipo', 'venda')->where('registro_id', $venda->id)->sole();
        $registroDoPagamento = DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->sole();
        $this->assertSame("{$registroDoPagamento->chave_idempotencia}:venda", $registroDaVenda->chave_idempotencia, 'LC11: as linhas derivadas levam a chave do pedido');
        $this->assertSame("{$registroDoPagamento->chave_idempotencia}:troca", DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $troca->id)->sole()->chave_idempotencia);
        $this->assertSame("{$registroDoPagamento->chave_idempotencia}:diferenca", DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $dif->id)->sole()->chave_idempotencia);
        $this->assertSame(1, EventoDominio::where('tipo', 'venda_desfeita')->where('chave_idempotencia', "{$registroDoPagamento->chave_idempotencia}:venda:evento")->count());
        $this->assertSame(3, EventoDominio::where('tipo', 'forma_pagamento_desfeita')->count(), 'um por pagamento desfeito');
        $this->assertSame($usuario, (int) $registroDaVenda->usuario_id);
        $this->assertSame(1, (int) $registroDaVenda->ocorrencia);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->count());

        $dif->refresh();
        $this->assertNull($dif->pago_em);
        $this->assertNotNull($dif->cancelada_em, 'a diferença fica cancelada');
        $this->assertSame(1, (int) $dif->numero_pagamento);

        app(OutboxService::class)->processarPendentes();
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001, 'o pagamento, a troca e a diferença voltam: a Carteira fica como antes');
        $this->assertSame('entrada', $this->lancamentoDe($p, ':desfeito')->tipo);
        $this->assertEqualsWithDelta(1250.45, (float) $this->lancamentoDe($p, ':desfeito')->valor, 0.001);
        $this->assertSame('saida', $this->lancamentoDe($dif, ':desfeito')->tipo);
        $this->assertEqualsWithDelta(1229.75, (float) $this->lancamentoDe($dif, ':desfeito')->valor, 0.001);
        $this->assertSame($diaDoPagamento, $this->lancamentoDe($dif, ':desfeito')->data_lancamento->toDateString(), 'na data em que a diferença foi paga');
        $this->assertSame('saida', $this->lancamentoDe($troca, ':desfeito')->tipo, 'a parcela da troca, na venda, também volta (um contrário por pagamento desfeito)');
        $this->assertSame(6, Lancamento::count(), 'três pagamentos, três contrários');
    }

    public function test_o_protocolo_fechado_pelo_pagamento_com_animal_reabre_ao_desfazer_e_o_dos_outros_nao_muda(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $piquete = $this->piquete($fazenda, 'Sede');
        $vaca = $this->animal($fazenda, 2310.70, $piquete->id);
        $outra = $this->animal($fazenda, 1875.15, $piquete->id);
        $vaca->update(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra->update(['sexo' => 'femea', 'categoria' => 'adulto']);
        $servico = app(ProtocoloReprodutivoService::class);
        $protocoloDaVaca = $servico->iniciar($usuario, $fazenda, [$vaca->id], $this->hoje($fazenda).' 08:00:00', 'protocolo-da-vaca')['protocolo']->id;
        $protocoloDaOutra = $servico->iniciar($usuario, $fazenda, [$outra->id], $this->hoje($fazenda).' 08:00:00', 'protocolo-da-outra')['protocolo']->id;
        $fechadas = fn (int $protocolo) => DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->count();

        $p = $this->parcela($fazenda, 'a_pagar', 1480.35, 'Frete #9');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $vaca->id, 'valor_animal' => 2790.60, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $venda = $this->vendaDaTroca($p);
        $etapasDaVaca = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloDaVaca)->whereNotNull('nao_feita_em')->get();
        $this->assertSame(2, $etapasDaVaca->count(), 'o pagamento fecha as etapas abertas do protocolo da vaca entregue');
        $this->assertSame(['venda'], $etapasDaVaca->pluck('saida_tipo')->unique()->all());
        $this->assertSame([(int) $venda->id], $etapasDaVaca->pluck('saida_id')->map(fn ($id) => (int) $id)->unique()->all());
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloDaVaca)->value('interrompido_em'));
        $this->assertSame(0, $fechadas($protocoloDaOutra));

        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->assertSame(0, $fechadas($protocoloDaVaca), 'as etapas que a saída fechou voltam a ficar abertas');
        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloDaVaca)->whereNotNull('saida_tipo')->count());
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloDaVaca)->value('interrompido_em'));
        $this->assertSame(0, $fechadas($protocoloDaOutra), 'o protocolo do outro animal não muda');
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloDaOutra)->value('interrompido_em'));
    }

    public function test_a_troca_e_a_diferenca_pedidas_direto_so_se_desfazem_pela_parcela_de_origem(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1750.15);
        $p = $this->parcela($fazenda, 'a_pagar', 1180.30, 'Frete #12');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1620.75, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $troca = $this->obrigacaoDaVenda($this->vendaDaTroca($p))->formasPagamento()->where('nome', 'Troca: Frete #12')->sole();
        $dif = $this->diferencaDe($p);
        $this->saldoDaCarteira();
        $antes = $this->efeitos();

        foreach ([$troca, $dif] as $filha) {
            $r = $this->desfazer($token, $filha->id)->assertStatus(422);
            $this->assertSame("Esta parcela nasceu do pagamento de 'Frete #12': para voltar atrás, desfaça o pagamento de 'Frete #12'.", $r->json('mensagem'));
        }

        $this->assertSame($antes, $this->efeitos());
        $this->assertNotNull($troca->fresh()->pago_em);
        $this->assertNotNull($dif->fresh()->pago_em);
    }

    public function test_a_diferenca_em_aberto_fica_cancelada_sem_lancamento_e_sai_de_pendentes(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1640.10);
        $p = $this->parcela($fazenda, 'a_pagar', 1370.65, 'Frete #8');
        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1905.35,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20',
        ])->assertOk();
        $dif = $this->diferencaDe($p);
        $this->assertNull($dif->pago_em);

        $this->desfazer($token, $p->id)->assertStatus(201);

        $dif->refresh();
        $this->assertNotNull($dif->cancelada_em);
        $this->assertSame(0, (int) $dif->numero_pagamento);
        $this->assertSame(0, Lancamento::where('forma_pagamento_id', $dif->id)->count());
        $ids = collect($this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}&status=pendente")->assertOk()->json('formas_pagamento'))->pluck('id');
        $this->assertTrue($ids->contains($p->id), 'a parcela desfeita volta a Pendentes');
        $this->assertFalse($ids->contains($dif->id), 'a diferença cancelada não aparece em Pendentes');
        $this->assertSame('ativo', $animal->fresh()->status);
    }

    public function test_a_parcela_cancelada_nao_se_paga(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1500.20);
        $p = $this->parcela($fazenda, 'a_pagar', 1100.55, 'Frete #9');
        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1612.65,
            'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-22',
        ])->assertOk();
        $dif = $this->diferencaDe($p);
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->assertNotNull($dif->fresh()->cancelada_em);
        $antes = $this->efeitos();

        $this->liquidar($token, $dif->id, [])->assertStatus(422);
        $this->liquidar($token, $dif->id, ['meio' => 'dinheiro'])->assertStatus(422);

        $this->assertNull($dif->fresh()->pago_em);
        $this->assertSame($antes, $this->efeitos());
    }

    public function test_o_piquete_arquivado_recusa_o_desfazer_sem_nenhum_efeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $piquete = $this->piquete($fazenda, 'Açude');
        $animal = $this->animal($fazenda, 1800.40, $piquete->id);
        $p = $this->parcela($fazenda, 'a_pagar', 1425.15, 'Frete #10');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1700.80, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $piquete->update(['arquivado_em' => now()]);
        app(OutboxService::class)->processarPendentes();
        $antes = $this->efeitos();

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertStringContainsString('que está arquivado', $r->json('mensagem'));
        $this->assertStringContainsString('reative', $r->json('mensagem'));
        $this->assertSame($antes, $this->efeitos());
        $this->assertNotNull($p->fresh()->pago_em);
        $this->assertSame('vendido', $animal->fresh()->status);
        $this->assertNull($this->diferencaDe($p)->cancelada_em);
    }

    public function test_em_arroba_com_animal_a_parcela_volta_a_pendente_em_arroba(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1300.70);
        $p = $this->parcela($fazenda, 'a_pagar', 4, 'Arrendamento', 'arroba', totalConta: 1400);
        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'cotacao_arroba' => 351.25, 'valor_animal' => 1530.40, 'acerto_diferenca' => 'dinheiro',
        ])->assertOk();
        $this->assertEqualsWithDelta(1405.00, (float) $p->fresh()->valor_liquidado_reais, 0.001);

        $this->desfazer($token, $p->id)->assertStatus(201);

        $p->refresh();
        $this->assertSame('arroba', $p->unidade);
        $this->assertEqualsWithDelta(4.00, (float) $p->valor, 0.001);
        $this->assertNull($p->pago_em);
        $this->assertNull($p->cotacao_arroba_na_liquidacao);
        $this->assertNull($p->valor_liquidado_reais);
        $this->assertNull($p->animal_id);
        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertNotNull($this->diferencaDe($p)->cancelada_em);
        app(OutboxService::class)->processarPendentes();
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $registro = DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->sole();
        $this->assertEqualsWithDelta(351.25, (float) json_decode($registro->detalhe, true)['cotacao_arroba'], 0.001);
    }

    public function test_a_receber_o_animal_recebido_fica_desfeito_e_o_contrario_e_uma_saida(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3000.60, 'Venda de novilhas');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 2400.15, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $p->refresh();
        $recebido = Animal::findOrFail($p->animal_id);
        $dif = $this->diferencaDe($p);
        $this->assertSame('ativo', $recebido->status);
        $this->assertEqualsWithDelta(2400.15, (float) $p->valor, 0.001, 'dividida: a parcela passa a valer o animal');
        $this->assertEqualsWithDelta(600.45, (float) $dif->valor, 0.001);
        $this->assertEqualsWithDelta(600.45, $this->saldoDaCarteira(), 0.001, 'o animal entra como compra paga; só a diferença entra no caixa');

        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->assertSame('desfeito', $recebido->fresh()->status);
        $p->refresh();
        $this->assertNull($p->pago_em);
        $this->assertNull($p->animal_id);
        $this->assertEqualsWithDelta(3000.60, (float) $p->valor, 0.001, 'volta ao valor da parcela, não ao do animal');
        $dif->refresh();
        $this->assertNull($dif->pago_em);
        $this->assertNotNull($dif->cancelada_em, 'a diferença criada no pagamento fica desfeita');
        app(OutboxService::class)->processarPendentes();
        $this->assertSame('saida', $this->lancamentoDe($dif, ':desfeito')->tipo, 'a conta era a receber: a diferença recebida era uma entrada');
        $this->assertEqualsWithDelta(600.45, (float) $this->lancamentoDe($dif, ':desfeito')->valor, 0.001);
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->count());
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $dif->id)->count());
    }

    public function test_a_receber_o_animal_recebido_com_fato_depois_e_recusado_sem_efeito(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 2810.35, 'Venda de garrotes');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 2810.35])->assertOk();
        $recebido = Animal::findOrFail($p->fresh()->animal_id);
        Pesagem::create(['fazenda_id' => $fazenda, 'animal_id' => $recebido->id, 'peso' => 287.40, 'data_pesagem' => $this->hoje().' 13:00:00', 'chave_idempotencia' => 'pes-1']);
        app(OutboxService::class)->processarPendentes();
        $antes = $this->efeitos();

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertStringStartsWith('Não dá para desfazer:', $r->json('mensagem'));
        $this->assertSame($antes, $this->efeitos());
        $this->assertSame('ativo', $recebido->fresh()->status);
        $this->assertNotNull($p->fresh()->pago_em);
    }

    public function test_a_parcela_dividida_volta_ao_nome_ao_valor_e_a_unidade_de_antes_e_o_resto_e_desfeito(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1300.55);
        $p = $this->parcela($fazenda, 'a_pagar', 6, 'Arrendamento do pasto', 'arroba', totalConta: 3000);
        $this->liquidar($token, $p->id, [
            'meio' => 'especie', 'animal_id' => $animal->id, 'cotacao_arroba' => 320.00, 'valor_animal' => 1500.40, 'acerto_diferenca' => 'dinheiro',
        ])->assertOk();
        $p->refresh();
        $this->assertSame('dinheiro', $p->unidade, 'dividida: a parcela passa a valer o animal, em reais');
        $this->assertEqualsWithDelta(1500.40, (float) $p->valor, 0.001);
        $resto = $this->diferencaDe($p);
        $this->assertEqualsWithDelta(419.60, (float) $resto->valor, 0.001);
        $this->assertSame($p->obrigacao_financeira_id, $resto->obrigacao_financeira_id, 'o resto mora na mesma conta');
        $this->assertNotNull($resto->pago_em);
        $this->assertEqualsWithDelta(-419.60, $this->saldoDaCarteira(), 0.001);

        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->desfazer($token, $p->id)->assertStatus(201);

        $p->refresh();
        $this->assertSame('arroba', $p->unidade, 'a unidade de antes');
        $this->assertEqualsWithDelta(6.0, (float) $p->valor, 0.001, 'o valor de antes');
        $this->assertSame('Arrendamento do pasto', $p->nome);
        $this->assertNull($p->pago_em);
        $this->assertNull($p->cotacao_arroba_na_liquidacao);
        $this->assertNull($p->animal_id);
        $this->assertSame('ativo', $animal->fresh()->status);
        $resto->refresh();
        $this->assertNull($resto->pago_em);
        $this->assertNotNull($resto->cancelada_em);
        $this->assertSame(
            2,
            DB::table('formas_pagamento_historico')->where('forma_pagamento_id', $p->id)->count(),
            'o liquidar gravou o estado de antes e o desfazer grava outra linha'
        );
        $registro = DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->sole();
        $this->assertSame($usuario, (int) $registro->usuario_id);
        $detalhe = json_decode($registro->detalhe, true);
        $this->assertSame('Arrendamento do pasto', $detalhe['dividida']['nome']);
        $this->assertEqualsWithDelta(6.0, (float) $detalhe['dividida']['valor'], 0.001);
        $this->assertSame('arroba', $detalhe['dividida']['unidade']);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $resto->id)->count());
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001, 'o pagamento, o resto e a troca voltam');
        $this->assertSame(6, Lancamento::count());
    }

    public function test_a_parcela_dividida_pode_ser_paga_de_novo_com_o_resto_do_pagamento_2(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1100.25);
        $p = $this->parcela($fazenda, 'a_pagar', 2200.00, 'Veterinário do rebanho');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1700.45, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-28'])->assertOk();
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->assertEqualsWithDelta(2200.00, (float) $p->fresh()->valor, 0.001);

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1650.10, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-29'])->assertOk();

        $restos = FormaPagamento::where('diferenca_de_forma_pagamento_id', $p->id)->orderBy('diferenca_do_pagamento')->get();
        $this->assertSame([1, 2], $restos->pluck('diferenca_do_pagamento')->map(fn ($n) => (int) $n)->all());
        $this->assertNotNull($restos[0]->cancelada_em);
        $this->assertNull($restos[1]->cancelada_em);
        $this->assertEqualsWithDelta(549.90, (float) $restos[1]->valor, 0.001);
        $this->assertEqualsWithDelta(1650.10, (float) $p->fresh()->valor, 0.001);
    }

    public function test_a_compra_do_animal_recebido_nao_se_desfaz_direto_e_o_desfazer_do_pagamento_a_desfaz_em_cascata(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3100.40, 'Venda de novilhas II');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3100.40])->assertOk();
        $compra = $this->compraDaTroca($p);
        $recebido = Animal::findOrFail($p->fresh()->animal_id);
        $antes = $this->efeitos();

        $r = $this->como($token)->postJson("/api/compras/{$compra->id}/desfazer", ['fazenda_id' => $fazenda, 'chave_idempotencia' => 'desfaz-compra-da-troca'])->assertStatus(422);

        $this->assertSame("A compra #{$compra->id} é o animal recebido em pagamento de 'Venda de novilhas II' e não se desfaz: para voltar atrás, desfaça o pagamento de 'Venda de novilhas II'.", $r->json('mensagem'));
        $this->assertSame($antes, $this->efeitos(), 'a recusa não muda nada');
        $this->assertSame('ativo', $recebido->fresh()->status);
        $this->assertSame(0, DB::table('desfazeres')->where('tipo', 'compra')->count());

        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'compra')->where('registro_id', $compra->id)->count(), 'a compra aparece desfeita pela cascata');
        $this->assertSame('desfeito', $recebido->fresh()->status);
    }

    public function test_a_venda_da_troca_paga_de_novo_continua_reconhecida_como_troca(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 1500.30);
        $p = $this->parcela($fazenda, 'a_pagar', 1437.20, 'Parcela do trator');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1912.45, 'acerto_diferenca' => 'dinheiro'])->assertOk();
        $primeira = $this->vendaDaTroca($p);
        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'valor_animal' => 1888.65, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $this->assertSame(2, (int) $p->fresh()->numero_pagamento);
        $this->assertSame([1, 2], FormaPagamento::where('diferenca_de_forma_pagamento_id', $p->id)->orderBy('diferenca_do_pagamento')->pluck('diferenca_do_pagamento')->map(fn ($n) => (int) $n)->all(), 'a diferença do pagamento 2 nasce ao lado da cancelada do 1');
        $segunda = Venda::where('chave_idempotencia', "forma-pagamento-{$p->id}:pagamento-2:especie")->sole();
        $this->assertNotSame($primeira->id, $segunda->id);
        $this->assertEqualsWithDelta(1888.65, (float) $segunda->valor_bruto, 0.001);
        $this->assertSame('vendido', $animal->fresh()->status);

        $r = $this->como($token)->getJson("/api/vendas/{$segunda->id}?fazenda_id={$fazenda}")->assertOk();
        $r->assertJsonPath('venda.origem.canal', 'pagamento_em_animal');
        $r->assertJsonPath('venda.origem.conta', 'Parcela do trator');
        $r->assertJsonPath('venda.animais.0.situacao.canal', 'pagamento_em_animal');
        $lista = collect($this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas'))->keyBy('id');
        $this->assertSame('pagamento_em_animal', $lista[$segunda->id]['canal']);

        $this->como($token)->postJson("/api/vendas/{$segunda->id}/corrigir", [
            'novos_animal_ids' => [$animal->id], 'novo_valor_bruto' => 1700.00, 'chave_idempotencia' => 'corrige-2a',
        ])->assertStatus(422)
            ->assertJsonPath('mensagem', "A venda #{$segunda->id} é o animal entregue em pagamento de 'Parcela do trator' e não se corrige: a troca é definitiva, como qualquer liquidação.");
        $this->assertSame(2, Venda::count());
    }

    public function test_a_chave_da_venda_da_troca_do_segundo_pagamento_desfeito_de_novo_usa_a_ocorrencia_2(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = $this->animal($fazenda, 990.50);
        $p = $this->parcela($fazenda, 'a_pagar', 800.15, 'Ração');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();
        $segunda = Venda::where('chave_idempotencia', "forma-pagamento-{$p->id}:pagamento-2:especie")->sole();

        $this->desfazer($token, $p->id)->assertStatus(201);

        $this->assertSame('ativo', $animal->fresh()->status);
        $this->assertSame(1, DB::table('desfazeres')->where('tipo', 'venda')->where('registro_id', $segunda->id)->count());
        $this->assertSame([1, 2], DB::table('desfazeres')->where('tipo', 'pagamento')->where('registro_id', $p->id)->orderBy('ocorrencia')->pluck('ocorrencia')->map(fn ($o) => (int) $o)->all());
        app(OutboxService::class)->processarPendentes();
        $this->assertNotNull($this->lancamentoDe($p, ':pagamento-2:desfeito'));
        $this->assertEqualsWithDelta(0.00, $this->saldoDaCarteira(), 0.001);
    }

    public function test_a_receber_o_animal_recebido_que_pariu_e_recusado_com_a_frase_e_o_nascimento_desfeito_solta(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('jose@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3320.75, 'Venda de vacas');
        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3320.75])->assertOk();
        $recebido = Animal::findOrFail($p->fresh()->animal_id);
        $recebido->update(['sexo' => 'femea', 'categoria' => 'adulto']);
        $nascimento = app(NascimentoService::class)->registrar($usuario, $fazenda, [['sexo' => 'femea', 'mae_id' => $recebido->id]], $this->hoje(), 'parto-recebida')['nascimento'];
        $antes = $this->efeitos();

        $r = $this->desfazer($token, $p->id)->assertStatus(422);

        $this->assertSame("Não dá para desfazer: a vaca nº {$recebido->id} teve um parto em ".Carbon::createFromFormat('!Y-m-d', $this->hoje())->format('d/m/Y').'. Desfaça o nascimento antes.', $r->json('mensagem'));
        $this->assertSame('nascimento', $r->json('fato.tipo'));
        $this->assertSame($antes, $this->efeitos());
        $this->assertSame('ativo', $recebido->fresh()->status);
        $this->assertNotNull($p->fresh()->pago_em);

        // controle: com o nascimento desfeito, o pagamento se desfaz
        app(DesfazerNascimentoService::class)->desfazer($usuario, $fazenda, $nascimento->id, 'desfaz-parto-recebida');
        $this->desfazer($token, $p->id)->assertStatus(201);
        $this->assertSame('desfeito', $recebido->fresh()->status);
    }
}
