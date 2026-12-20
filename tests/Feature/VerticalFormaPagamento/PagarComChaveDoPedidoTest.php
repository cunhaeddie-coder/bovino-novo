<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Funcionario;
use App\Models\Lancamento;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\Desfazer\DesfazerPagamentoService;
use App\Services\FolhaPagamentoService;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LC14 (padrão da LSV4): o "Pagar" aceita uma chave do pedido (`chave_idempotencia`, opcional). O reenvio com a mesma chave
 * responde "já paga" mesmo depois de um desfazer, sem gravar nada. Sem a chave, o comportamento é o de sempre.
 */
class PagarComChaveDoPedidoTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $usuario;

    private int $fazendaA;

    private int $fazendaB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazendaA = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->fazendaB = Fazenda::create(['nome' => 'Fazenda Bonita'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuario = $usuario->id;
        foreach ([$this->fazendaA, $this->fazendaB] as $fazenda) {
            Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        }
        $this->token = Usuario::findOrFail($usuario->id)->createToken('teste')->plainTextToken;
    }

    /** Uma parcela pendente de uma folha de pagamento, com o salário dado (valores diferentes entre si, para distinguir uma da outra). */
    private function parcela(int $fazenda, string $nome, float $salario): int
    {
        Funcionario::create([
            'fazenda_id' => $fazenda, 'nome' => $nome, 'salario' => $salario, 'status' => 'ativo',
            'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-{$fazenda}-{$nome}",
        ]);
        $r = app(FolhaPagamentoService::class)->gerarMes($this->usuario, $fazenda, '2026-09');

        return ObrigacaoFinanceira::where('folha_pagamento_id', $r['geradas'][0]->id)->firstOrFail()->formasPagamento()->firstOrFail()->id;
    }

    private function pagar(int $forma, array $corpo = [])
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson("/api/formas-pagamento/{$forma}/liquidar", $corpo);
    }

    private function eventosDePagamento(int $forma)
    {
        return EventoDominio::where('tipo', 'forma_pagamento_liquidada')->where('payload->forma_pagamento_id', $forma)->get();
    }

    public function test_reenvio_com_a_mesma_chave_depois_do_desfazer_responde_ja_paga_sem_gravar(): void
    {
        $forma = $this->parcela($this->fazendaA, 'Eddie', 3111.11);

        $this->pagar($forma, ['chave_idempotencia' => 'clique-1'])->assertOk()->assertJsonPath('ja_liquidada', false);
        app(DesfazerPagamentoService::class)->desfazer($this->usuario, $forma, 'desfaz-1');
        $this->assertNull(FormaPagamento::findOrFail($forma)->pago_em);

        app(OutboxService::class)->processarPendentes();
        $lancamentos = Lancamento::count();
        $eventos = EventoDominio::count();
        $liquidacoes = $this->eventosDePagamento($forma)->count();

        $this->pagar($forma, ['chave_idempotencia' => 'clique-1'])->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertNull(FormaPagamento::findOrFail($forma)->pago_em, 'a parcela continua não paga');
        $this->assertSame($liquidacoes, $this->eventosDePagamento($forma)->count());
        $this->assertSame($eventos, EventoDominio::count(), 'nenhum evento novo');
        app(OutboxService::class)->processarPendentes();
        $this->assertSame($lancamentos, Lancamento::count(), 'nenhum lançamento novo na conta');
        $this->assertSame('clique-1', $this->eventosDePagamento($forma)->first()->payload['chave_do_pedido']);
    }

    public function test_pagar_sem_chave_continua_como_antes(): void
    {
        $forma = $this->parcela($this->fazendaA, 'Eddie', 3111.11);

        $this->pagar($forma)->assertOk()->assertJsonPath('ja_liquidada', false);
        $this->assertNotNull(FormaPagamento::findOrFail($forma)->pago_em);
        $this->assertNull($this->eventosDePagamento($forma)->first()->payload['chave_do_pedido']);

        $this->pagar($forma)->assertOk()->assertJsonPath('ja_liquidada', true);

        // Sem chave, depois do desfazer, um novo "Pagar" paga de novo (o pagamento número 2), como hoje.
        app(DesfazerPagamentoService::class)->desfazer($this->usuario, $forma, 'desfaz-2');
        $this->pagar($forma)->assertOk()->assertJsonPath('ja_liquidada', false);
        $this->assertNotNull(FormaPagamento::findOrFail($forma)->pago_em);
        $this->assertSame(2, $this->eventosDePagamento($forma)->count());
    }

    public function test_a_mesma_chave_em_outra_parcela_ou_outra_fazenda_nao_devolve_o_pagamento_de_la(): void
    {
        $a1 = $this->parcela($this->fazendaA, 'Eddie', 3111.11);
        $a2 = $this->parcela($this->fazendaA, 'Bruno', 4222.22);
        $b1 = $this->parcela($this->fazendaB, 'Carla', 5333.33);

        $this->pagar($a1, ['chave_idempotencia' => 'clique-9'])->assertOk()->assertJsonPath('ja_liquidada', false);
        app(DesfazerPagamentoService::class)->desfazer($this->usuario, $a1, 'desfaz-9');

        // Outra parcela, mesma chave: paga a dela, não responde com o pagamento da primeira.
        $r = $this->pagar($a2, ['chave_idempotencia' => 'clique-9'])->assertOk()->assertJsonPath('ja_liquidada', false);
        $r->assertJsonPath('forma_pagamento.id', $a2);
        $this->assertSame('4222.22', number_format((float) $r->json('forma_pagamento.valor_liquidado_reais'), 2, '.', ''));
        $this->assertNull(FormaPagamento::findOrFail($a1)->pago_em);

        // Outra fazenda, mesma chave: idem.
        $r = $this->pagar($b1, ['chave_idempotencia' => 'clique-9'])->assertOk()->assertJsonPath('ja_liquidada', false);
        $r->assertJsonPath('forma_pagamento.id', $b1);
        $this->assertSame('5333.33', number_format((float) $r->json('forma_pagamento.valor_liquidado_reais'), 2, '.', ''));
        $this->assertSame(1, $this->eventosDePagamento($b1)->count());
    }
}
