<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Exceptions\RecusaPorFato;
use App\Mail\ContratacaoDesfeita;
use App\Models\ComissaoPlataforma;
use App\Models\Desfazer;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\Desfazer\DesfazerContratacaoFreteService;
use App\Services\FormaPagamentoService;
use App\Services\LeiturasDoFrete;
use App\Services\OrdemFreteService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * O desfazer da contratação (FM2 = A, DE20, INV-043 e INV-044): o pedido volta cancelado, a conta a pagar e a comissão ficam canceladas,
 * o lance contratado fica como está e o motorista recebe o aviso. Só enquanto a conta não foi paga e o frete não foi feito.
 * R3: o frete custa R$ 5.480,00, a comissão é 10% (R$ 548,00) e o vencimento é diferente do dia do desfazer.
 */
class DesfazerContratacaoTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private Motorista $motorista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->dono = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete(Usuario::create(['nome' => 'Admin', 'eh_administrador' => true])->id, 10.0);
        $this->motorista = $this->motoristaAprovado('Carlos');
    }

    private function contratado(string $chave = 'p1', float $valor = 5480.00): OrdemFrete
    {
        return $this->freteContratado($this->dono, $this->fazenda, $this->motorista, $valor, $chave, '2027-01-20');
    }

    private function desfazer(OrdemFrete $ordem, string $chave = 'd1', ?string $motivo = 'O caminhão quebrou'): array
    {
        return app(DesfazerContratacaoFreteService::class)->desfazer($this->dono, $this->fazenda, $ordem->id, $chave, $motivo);
    }

    public function test_desfazer_cancela_o_pedido_a_conta_a_comissao_e_avisa_o_motorista(): void
    {
        Mail::fake();
        $ordem = $this->contratado();
        $forma = DB::table('formas_pagamento')->where('nome', "Frete #{$ordem->id}")->first();
        $this->assertEquals(5480.00, (float) $forma->valor);
        $this->assertEquals(548.00, (float) ComissaoPlataforma::where('ordem_frete_id', $ordem->id)->value('valor_comissao'));

        $r = $this->desfazer($ordem);

        $this->assertFalse($r['reenvio_detectado']);
        $o = $ordem->fresh();
        $this->assertSame('cancelada', $o->status);
        $this->assertSame($this->motorista->id, $o->motorista_id, 'o pedido guarda com quem estava contratado');
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $forma->id)->value('cancelada_em'));
        $this->assertNotNull(ComissaoPlataforma::where('ordem_frete_id', $ordem->id)->value('cancelada_em'));
        $this->assertSame('aceita', DB::table('propostas_frete')->where('ordem_frete_id', $ordem->id)->value('status'), 'o lance contratado fica como está');
        $d = Desfazer::where('tipo', 'frete_contratacao')->firstOrFail();
        $this->assertSame($ordem->id, (int) $d->registro_id);
        $this->assertSame('O caminhão quebrou', $d->motivo);
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'ordem_frete_contratacao_desfeita', 'fazenda_id' => $this->fazenda, 'usuario_id' => $this->dono]);
        Mail::assertSent(ContratacaoDesfeita::class, fn ($e) => $e->hasTo($this->motorista->usuario->email));
    }

    public function test_depois_de_desfeito_o_motorista_ve_a_situacao_e_perde_o_acesso_ao_frete_e_a_conta_nao_se_paga(): void
    {
        $ordem = $this->contratado();
        $this->desfazer($ordem);

        $lances = collect(app(LeiturasDoFrete::class)->lances($this->motorista->usuario_id))->pluck('situacao', 'pedido.id');
        $this->assertSame('contratacao_desfeita', $lances[$ordem->id]);
        try {
            app(LeiturasDoFrete::class)->frete($this->motorista->usuario_id, $ordem->id);
            $this->fail('o frete desfeito não se lê');
        } catch (DomainException $e) {
            $this->assertSame('Este frete não foi encontrado.', $e->getMessage());
        }

        $forma = DB::table('formas_pagamento')->where('nome', "Frete #{$ordem->id}")->value('id');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^Esta parcela foi cancelada em \d{2}\/\d{2}\/\d{4} e não se paga\.$/');
        app(FormaPagamentoService::class)->liquidar($this->dono, (int) $forma);
    }

    public function test_a_mesma_chave_e_o_reenvio_e_outra_chave_diz_que_ja_foi_desfeita(): void
    {
        Mail::fake();
        $ordem = $this->contratado();
        $this->desfazer($ordem, 'mesma');

        $this->assertTrue($this->desfazer($ordem, 'mesma')['reenvio_detectado']);
        $this->assertSame(1, Desfazer::count());
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'ordem_frete_contratacao_desfeita')->count());
        Mail::assertSent(ContratacaoDesfeita::class, 1);

        $hoje = HojeDaFazenda::de($this->fazenda)->data();
        $esperada = 'Esta contratação já foi desfeita em '.implode('/', array_reverse(explode('-', $hoje))).'.';
        try {
            $this->desfazer($ordem, 'outra');
            $this->fail('deveria recusar');
        } catch (DomainException $e) {
            $this->assertSame($esperada, $e->getMessage());
        }
    }

    public function test_a_chave_de_outro_desfazer_e_recusada_sem_efeito(): void
    {
        $a = $this->contratado('pa', 5480.00);
        $b = $this->contratado('pb', 6120.00);
        $this->desfazer($a, 'k');

        $this->expectExceptionMessage('A chave de reenvio já pertence a outro desfazer: nenhum efeito aplicado.');
        try {
            $this->desfazer($b, 'k');
        } finally {
            $this->assertSame('aceita', $b->fresh()->status);
        }
    }

    public function test_com_a_conta_paga_recusa_pelo_fato_e_nada_muda(): void
    {
        $ordem = $this->contratado();
        $forma = (int) DB::table('formas_pagamento')->where('nome', "Frete #{$ordem->id}")->value('id');
        app(FormaPagamentoService::class)->liquidar($this->dono, $forma);
        $dia = DB::table('formas_pagamento')->where('id', $forma)->value('pago_em');
        $dia = implode('/', array_reverse(explode('-', substr((string) $dia, 0, 10))));

        try {
            $this->desfazer($ordem);
            $this->fail('deveria recusar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: a conta deste frete foi paga em {$dia}. Desfaça o pagamento antes.", $e->getMessage());
            $this->assertSame('forma_pagamento', $e->fato['tipo']);
            $this->assertSame($forma, $e->fato['id']);
        }
        $this->assertSame('aceita', $ordem->fresh()->status);
        $this->assertNull(DB::table('formas_pagamento')->where('id', $forma)->value('cancelada_em'));
        $this->assertNull(ComissaoPlataforma::where('ordem_frete_id', $ordem->id)->value('cancelada_em'));
        $this->assertSame(0, Desfazer::count());
    }

    public function test_frete_feito_nao_se_desfaz_e_o_nao_contratado_e_o_de_outra_fazenda_tambem_nao(): void
    {
        $feito = $this->contratado('feito');
        $dia = HojeDaFazenda::de($this->fazenda)->data();
        app(OrdemFreteService::class)->concluir($this->dono, $feito->id, $dia);
        $esperado = 'Não dá para desfazer: este frete foi feito em '.implode('/', array_reverse(explode('-', $dia))).'.';

        $aberto = $this->pedirFrete($this->dono, $this->fazenda, 'aberto', ['cabecas' => 18]);

        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $donoOutra = Usuario::create(['nome' => 'Rui'])->id;
        Papel::create(['usuario_id' => $donoOutra, 'fazenda_id' => $outra, 'papel' => 'dono']);

        $casos = [
            [fn () => $this->desfazer($feito), $esperado],
            [fn () => $this->desfazer($aberto, 'x2'), 'Este pedido não está contratado.'],
            [fn () => app(DesfazerContratacaoFreteService::class)->desfazer($donoOutra, $outra, $feito->id, 'x3'), 'Pedido não encontrado.'],
        ];
        foreach ($casos as [$acao, $frase]) {
            try {
                $acao();
                $this->fail("deveria recusar: {$frase}");
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }
        $this->assertSame('concluida', $feito->fresh()->status);
        $this->assertSame(0, Desfazer::count());
    }

    public function test_a_rota_desfaz_e_quem_nao_opera_a_fazenda_e_recusado(): void
    {
        $ordem = $this->contratado();
        $token = fn (int $id) => Usuario::findOrFail($id)->createToken('t')->plainTextToken;
        $estranho = Usuario::create(['nome' => 'Estranho'])->id;

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token($estranho))->postJson("/api/ordens-frete/{$ordem->id}/desfazer-contratacao", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'h1'])
            ->assertStatus(422);
        $this->assertSame('aceita', $ordem->fresh()->status);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token($this->dono))->postJson("/api/ordens-frete/{$ordem->id}/desfazer-contratacao", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'h1', 'motivo' => 'Mudou o plano'])
            ->assertStatus(201)->assertJsonPath('reenvio_detectado', false)->assertJsonPath('ordem_frete.status', 'cancelada');
    }

    public function test_so_o_desfazer_leva_o_pedido_contratado_a_cancelado(): void
    {
        $ordem = $this->contratado();

        $this->expectException(DomainException::class);
        app(OrdemFreteService::class)->cancelar($this->dono, $ordem->id);
    }
}
