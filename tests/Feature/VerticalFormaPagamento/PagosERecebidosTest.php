<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\CompraInsumoDesfeita;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\CompraInsumoService;
use App\Services\FormaPagamentoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * DAc9 (B13) — GET /api/pagos-e-recebidos?fazenda_id= : o que já foi pago e
 * recebido, só as formas pagas da fazenda, a venda corrigida pela versão
 * atual (uma vez), a compra de insumo desfeita com a volta do valor; os
 * totais são a soma dos itens e fecham com a Carteira.
 */
class PagosERecebidosTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    private function ler(string $token, int $fazenda)
    {
        return $this->como($token)->getJson("/api/pagos-e-recebidos?fazenda_id={$fazenda}");
    }

    /** @return array{0: float, 1: float} soma dos itens: pago, recebido */
    private function somaDosItens(array $itens): array
    {
        $pago = collect($itens)->where('direcao', 'pago')->sum(fn ($i) => (float) $i['valor']);
        $recebido = collect($itens)->where('direcao', 'recebido')->sum(fn ($i) => (float) $i['valor']);

        return [round($pago, 2), round($recebido, 2)];
    }

    public function test_venda_corrigida_aparece_uma_vez_e_a_pendente_e_a_de_outra_fazenda_ficam_fora(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        [$outra, , $tokenOutra] = $this->fazendaComDono('beto@x.com');
        $a1 = $this->animal($fazenda, 90)->id;

        $vendas = app(VendaService::class);
        $original = $vendas->registrar($usuario, $fazenda, [$a1], 7340.00, '2026-11-03 09:00:00', 'pr-venda')['venda'];
        $primeira = $vendas->corrigir($usuario, $original->id, [$a1], 6915.50, 'pr-c1')['correcao'];
        $atual = $vendas->corrigir($usuario, $primeira->id, [$a1], 7120.25, 'pr-c2')['correcao'];

        // compra de animal paga em dinheiro; uma parcela pendente; outra fazenda com o seu pagamento
        $compra = $this->parcela($fazenda, 'a_pagar', 3860.40, 'à vista');
        app(FormaPagamentoService::class)->liquidar($usuario, $compra->id);
        $this->parcela($fazenda, 'a_pagar', 999.99, 'Parcela futura');
        $alheia = $this->parcela($outra, 'a_pagar', 555.55, 'à vista');
        app(FormaPagamentoService::class)->liquidar(Usuario::where('email', 'beto@x.com')->value('id'), $alheia->id);

        $r = $this->ler($token, $fazenda)->assertOk();

        $itens = $r->json('itens');
        $this->assertCount(2, $itens);
        $r->assertJsonPath('total_pago', '3860.40')->assertJsonPath('total_recebido', '7120.25');

        $venda = collect($itens)->firstWhere('direcao', 'recebido');
        $this->assertSame('7120.25', $venda['valor']);
        $this->assertSame('venda', $venda['origem']['tipo']);
        $this->assertTrue($venda['origem']['corrigida']);
        $this->assertFalse($venda['origem']['desfeita']);
        $this->assertSame(1, $venda['origem']['animais']);
        $this->assertSame('dinheiro', $venda['meio']);
        $this->assertNull($venda['animal_id']);
        $this->assertNotNull($venda['forma_pagamento_id']);

        $paga = collect($itens)->firstWhere('direcao', 'pago');
        $this->assertSame('3860.40', $paga['valor']);
        $this->assertSame('compra', $paga['origem']['tipo']);
        $this->assertFalse($paga['origem']['corrigida']);
        $this->assertSame('à vista', $paga['nome']);

        // a outra fazenda vê só o dela
        $this->ler($tokenOutra, $outra)->assertOk()->assertJsonPath('total_pago', '555.55')->assertJsonPath('total_recebido', '0.00');
        $this->assertCount(1, $this->ler($tokenOutra, $outra)->json('itens'));
    }

    public function test_os_totais_sao_a_soma_dos_itens_e_fecham_com_a_carteira(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        $a1 = $this->animal($fazenda, 90)->id;
        $a2 = $this->animal($fazenda, 95)->id;

        $vendas = app(VendaService::class);
        $original = $vendas->registrar($usuario, $fazenda, [$a1], 5210.00, '2026-11-03 09:00:00', 'cx-venda')['venda'];
        $vendas->corrigir($usuario, $original->id, [$a1], 5486.75, 'cx-c1');
        $vendas->registrar($usuario, $fazenda, [$a2], 2310.30, '2026-11-09 09:00:00', 'cx-venda-2');

        $pagar = $this->parcela($fazenda, 'a_pagar', 4120.10, 'à vista');
        app(FormaPagamentoService::class)->liquidar($usuario, $pagar->id);
        $frete = $this->parcela($fazenda, 'a_pagar', 618.45, 'Frete #3');
        app(FormaPagamentoService::class)->liquidar($usuario, $frete->id);

        $r = $this->ler($token, $fazenda)->assertOk();
        [$pago, $recebido] = $this->somaDosItens($r->json('itens'));

        $this->assertEqualsWithDelta(4738.55, $pago, 0.001);
        $this->assertEqualsWithDelta(7797.05, $recebido, 0.001);
        $r->assertJsonPath('total_pago', '4738.55')->assertJsonPath('total_recebido', '7797.05');

        // a prova cruzada: recebido − pago = o saldo da Carteira (fazenda do titular com só ela)
        $this->assertEqualsWithDelta(7797.05 - 4738.55, $this->saldoDaCarteira(), 0.001);

        // do mais novo ao mais antigo (pago_em, depois id)
        $ids = collect($r->json('itens'))->pluck('forma_pagamento_id')->all();
        $ordenados = collect($r->json('itens'))->sortByDesc(fn ($i) => $i['data'].sprintf('%010d', $i['forma_pagamento_id']))->pluck('forma_pagamento_id')->values()->all();
        $this->assertSame($ordenados, $ids);
    }

    public function test_parcela_em_arroba_entra_pelo_valor_em_reais(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 36, 'Parcela em arroba', 'arroba', '2026-02-10', 11000.00);
        app(FormaPagamentoService::class)->liquidar($usuario, $p->id, null, 298.40);

        $r = $this->ler($token, $fazenda)->assertOk();

        $this->assertSame('10742.40', $r->json('itens.0.valor'));
        $this->assertSame('recebido', $r->json('itens.0.direcao'));
        $r->assertJsonPath('total_recebido', '10742.40')->assertJsonPath('total_pago', '0.00');
        $this->assertEqualsWithDelta(10742.40, $this->saldoDaCarteira(), 0.001);
    }

    public function test_troca_paga_com_animal_mostra_o_meio_animal(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        $animal = $this->animal($fazenda, 1800);
        $p = $this->parcela($fazenda, 'a_pagar', 1340.00, 'Parcela do pasto');
        app(FormaPagamentoService::class)->liquidar($usuario, $p->id, $animal->id, null, 'especie', 1740.00, 'dinheiro');

        $r = $this->ler($token, $fazenda)->assertOk();
        $itens = collect($r->json('itens'));

        $troca = $itens->firstWhere('forma_pagamento_id', $p->id);
        $this->assertSame('animal', $troca['meio']);
        $this->assertSame($animal->id, $troca['animal_id']);
        $this->assertSame('1340.00', $troca['valor']);
        $this->assertSame('pago', $troca['direcao']);

        $diferenca = $itens->firstWhere('nome', 'Diferença da troca: Parcela do pasto');
        $this->assertNotNull($diferenca);
        $this->assertSame('400.00', $diferenca['valor']);
        $this->assertSame('recebido', $diferenca['direcao']);

        [$pago, $recebido] = $this->somaDosItens($r->json('itens'));
        $r->assertJsonPath('total_pago', number_format($pago, 2, '.', ''))->assertJsonPath('total_recebido', number_format($recebido, 2, '.', ''));
        $this->assertEqualsWithDelta($recebido - $pago, $this->saldoDaCarteira(), 0.001);
    }

    public function test_compra_de_insumo_desfeita_mostra_a_compra_e_a_volta_do_valor(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        $fornecedor = Fornecedor::create(['nome' => 'Casa Veterinária Cerrado', 'fazenda_dona_id' => $fazenda])->id;
        $compra = app(CompraInsumoService::class)->registrar($usuario, $fazenda, $fornecedor, [
            ['insumo_novo' => ['nome' => 'Vermífugo', 'unidade' => 'frasco'], 'quantidade' => 8, 'valor_unitario' => 47.50],
        ], '2026-11-12', 'pr-ci-1')['compra'];

        // a compra desfeita: o fato, a obrigação de volta e a forma paga (o desfazer real é a A07)
        CompraInsumoDesfeita::create(['fazenda_id' => $fazenda, 'compra_insumo_id' => $compra->id, 'usuario_id' => $usuario, 'chave_idempotencia' => 'pr-des-1']);
        $volta = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'compra_insumo_desfeita_id' => CompraInsumoDesfeita::sole()->id, 'direcao' => 'a_receber', 'valor' => 380.00]);
        $forma = FormaPagamento::create(['obrigacao_financeira_id' => $volta->id, 'nome' => 'à vista', 'unidade' => 'dinheiro', 'valor' => 380.00, 'data' => '2026-11-12', 'vencimento' => '2026-11-12']);
        app(FormaPagamentoService::class)->liquidar($usuario, $forma->id);

        $r = $this->ler($token, $fazenda)->assertOk();
        $itens = collect($r->json('itens'));
        $this->assertCount(2, $itens);

        $paga = $itens->firstWhere('direcao', 'pago');
        $this->assertSame('compra_insumo', $paga['origem']['tipo']);
        $this->assertTrue($paga['origem']['desfeita']);
        $this->assertSame('Casa Veterinária Cerrado', $paga['origem']['outra_parte']);
        $this->assertSame('380.00', $paga['valor']);

        $recebida = $itens->firstWhere('direcao', 'recebido');
        $this->assertSame('compra_insumo_desfeita', $recebida['origem']['tipo']);
        $this->assertSame('380.00', $recebida['valor']);

        $r->assertJsonPath('total_pago', '380.00')->assertJsonPath('total_recebido', '380.00');
        $this->assertEqualsWithDelta(0.0, $this->saldoDaCarteira(), 0.001);
    }

    public function test_o_gerente_tambem_le(): void
    {
        [$fazenda, $usuario] = $this->fazendaComDono('ana@x.com');
        $p = $this->parcela($fazenda, 'a_pagar', 712.30, 'à vista');
        app(FormaPagamentoService::class)->liquidar($usuario, $p->id);

        $gerente = app(AuthService::class)->registrar('Carlos', 'carlos@x.com', null, 'senha123');
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $fazenda, 'papel' => 'gerente']);
        $tokenGerente = Usuario::where('email', 'carlos@x.com')->firstOrFail()->createToken('teste')->plainTextToken;

        $this->ler($tokenGerente, $fazenda)->assertOk()->assertJsonPath('total_pago', '712.30');
    }

    public function test_quem_nao_tem_relacao_com_a_fazenda_e_recusado(): void
    {
        [$fazenda] = $this->fazendaComDono('ana@x.com');
        [, , $tokenOutro] = $this->fazendaComDono('beto@x.com');

        $this->ler($tokenOutro, $fazenda)->assertStatus(422);
    }
}
