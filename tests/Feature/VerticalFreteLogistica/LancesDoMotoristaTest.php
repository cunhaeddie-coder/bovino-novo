<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\PropostaFrete;
use App\Models\Usuario;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\MotoristaService;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * O lance (DE15, LFR3): dar, o reenvio pela chave, retirar, as situações na lista do motorista, a contratação pelo dono e o que cada um
 * dos outros motoristas passa a ver. R3: lances de valores diferentes (R$ 4.900,00, 5.300,00, 5.120,00).
 */
class LancesDoMotoristaTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private int $fazenda;

    private int $dono;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->dono = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete(Usuario::create(['nome' => 'Admin', 'eh_administrador' => true])->id, 10.0);
    }

    private function como(Usuario|int $usuario): self
    {
        $u = $usuario instanceof Usuario ? $usuario : Usuario::findOrFail($usuario);
        $this->app['auth']->forgetGuards(); // o guard guarda a conta do pedido anterior

        return $this->withHeader('Authorization', 'Bearer '.$u->createToken('t')->plainTextToken);
    }

    public function test_dar_lance_grava_o_valor_o_evento_com_o_autor_e_a_chave_repetida_e_o_reenvio(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1');

        $r = $this->como($m->usuario_id)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 4900.00, 'chave_idempotencia' => 'k1']);
        $r->assertStatus(201)->assertJsonPath('reenvio_detectado', false)->assertJsonPath('lance.situacao', 'pendente');

        $de_novo = $this->como($m->usuario_id)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 4900.00, 'chave_idempotencia' => 'k1']);
        $de_novo->assertStatus(200)->assertJsonPath('reenvio_detectado', true)->assertJsonPath('lance.id', $r->json('lance.id'));

        $this->assertSame(1, PropostaFrete::count());
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'lance_frete_dado')->where('usuario_id', $m->usuario_id)->count());
    }

    public function test_a_chave_de_outro_lance_com_valor_diferente_e_recusada_sem_efeito(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1');
        app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1');

        $this->como($m->usuario_id)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 5300.00, 'chave_idempotencia' => 'k1'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'A chave de reenvio já pertence a outro lance: nenhum efeito aplicado.');
        $this->assertSame('4900.00', number_format((float) PropostaFrete::firstOrFail()->valor_proposto, 2, '.', ''));
    }

    public function test_so_um_lance_pendente_por_pedido_e_depois_de_retirar_pode_dar_outro(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1');
        $primeiro = app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1')['proposta'];

        try {
            app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 5300.00, 'k2');
            $this->fail('deveria recusar');
        } catch (DomainException $e) {
            $this->assertSame('Você já tem um lance neste pedido. Retire o lance antes de dar outro.', $e->getMessage());
        }

        $this->como($m->usuario_id)->postJson("/api/motorista/lances/{$primeiro->id}/retirar")->assertOk()->assertJsonPath('lance.situacao', 'retirado');
        $segundo = app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 5120.00, 'k3')['proposta'];

        $this->assertSame('retirada', $primeiro->fresh()->status);
        $this->assertNotNull($primeiro->fresh()->retirada_em);
        $this->assertSame('pendente', $segundo->fresh()->status);
        $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'lance_frete_retirado', 'usuario_id' => $m->usuario_id]);
    }

    public function test_retirar_duas_vezes_e_o_mesmo_estado_e_so_o_dono_do_lance_retira(): void
    {
        $m = $this->motoristaAprovado();
        $outro = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1');
        $lance = app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1')['proposta'];

        $this->como($outro->usuario_id)->postJson("/api/motorista/lances/{$lance->id}/retirar")->assertStatus(422)->assertJsonPath('mensagem', 'Este lance não foi encontrado.');
        $this->assertSame('pendente', $lance->fresh()->status);

        $this->como($m->usuario_id)->postJson("/api/motorista/lances/{$lance->id}/retirar")->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->como($m->usuario_id)->postJson("/api/motorista/lances/{$lance->id}/retirar")->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'lance_frete_retirado')->count());
    }

    public function test_lance_zero_ou_negativo_e_o_pedido_fechado_sao_recusados(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1');

        $this->como($m->usuario_id)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 0, 'chave_idempotencia' => 'k0'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'O lance tem de ser maior que zero.');

        app(OrdemFreteService::class)->cancelar($this->dono, $ordem->id);
        $this->como($m->usuario_id)->postJson("/api/motorista/fretes-abertos/{$ordem->id}/lances", ['valor' => 4900.00, 'chave_idempotencia' => 'k1'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Este pedido não está mais aberto.');
        $this->como($m->usuario_id)->postJson('/api/motorista/fretes-abertos/99999/lances', ['valor' => 4900.00, 'chave_idempotencia' => 'k2'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Este pedido não está mais aberto.');
    }

    public function test_as_situacoes_do_lance_na_lista_do_motorista(): void
    {
        $contratado = $this->motoristaAprovado();
        $perdedor = $this->motoristaAprovado();
        $svc = app(PropostaFreteService::class);

        $pedido1 = $this->pedirFrete($this->dono, $this->fazenda, 'p1');
        $vence = $svc->darLance($contratado->usuario_id, $pedido1->id, 4900.00, 'a1')['proposta'];
        $svc->darLance($perdedor->usuario_id, $pedido1->id, 5300.00, 'b1');
        $svc->aceitarProposta($this->dono, $pedido1->id, $vence->id, '2026-12-31');

        $pedido2 = $this->pedirFrete($this->dono, $this->fazenda, 'p2', ['cabecas' => 20]);
        $retirado = $svc->darLance($perdedor->usuario_id, $pedido2->id, 5120.00, 'b2')['proposta'];
        $svc->retirar($perdedor->usuario_id, $retirado->id);

        $pedido3 = $this->pedirFrete($this->dono, $this->fazenda, 'p3', ['cabecas' => 30]);
        $svc->darLance($perdedor->usuario_id, $pedido3->id, 4780.00, 'b3');
        app(OrdemFreteService::class)->cancelar($this->dono, $pedido3->id);

        $pedido4 = $this->pedirFrete($this->dono, $this->fazenda, 'p4', ['cabecas' => 44]);
        $svc->darLance($perdedor->usuario_id, $pedido4->id, 4650.00, 'b4');

        $do_perdedor = collect($this->como($perdedor->usuario_id)->getJson('/api/motorista/lances')->assertOk()->json('lances'))->pluck('situacao', 'pedido.id');
        $this->assertSame('nao_escolhido', $do_perdedor[$pedido1->id]);
        $this->assertSame('retirado', $do_perdedor[$pedido2->id]);
        $this->assertSame('pedido_cancelado', $do_perdedor[$pedido3->id]);
        $this->assertSame('pendente', $do_perdedor[$pedido4->id]);

        $do_contratado = collect($this->como($contratado->usuario_id)->getJson('/api/motorista/lances')->json('lances'))->pluck('situacao', 'pedido.id');
        $this->assertSame('contratado', $do_contratado[$pedido1->id]);
    }

    public function test_aceitar_o_lance_recusa_os_outros_manda_o_telefone_so_ao_contratado_e_repetir_e_o_reenvio(): void
    {
        $contratado = $this->motoristaAprovado();
        $perdedor = $this->motoristaAprovado();
        $svc = app(PropostaFreteService::class);
        $ordem = $this->pedirFrete($this->dono, $this->fazenda, 'p1', ['telefone_contato' => '(67) 98888-7766', 'embarque' => 'Porteira do Cedro']);
        $vence = $svc->darLance($contratado->usuario_id, $ordem->id, 4900.00, 'a1')['proposta'];
        $perde = $svc->darLance($perdedor->usuario_id, $ordem->id, 5300.00, 'b1')['proposta'];

        $this->como($perdedor->usuario_id)->getJson("/api/motorista/fretes/{$ordem->id}")->assertStatus(422)->assertJsonPath('mensagem', 'Este frete não foi encontrado.');

        $r = $svc->aceitarProposta($this->dono, $ordem->id, $vence->id, '2026-12-31');
        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame('recusada', $perde->fresh()->status);
        $this->assertTrue($svc->aceitarProposta($this->dono, $ordem->id, $vence->id, '2026-12-31')['reenvio_detectado']);
        $this->assertSame(1, DB::table('obrigacoes_financeiras')->where('ordem_frete_id', $ordem->id)->count());

        $frete = $this->como($contratado->usuario_id)->getJson("/api/motorista/fretes/{$ordem->id}")->assertOk()->json('frete');
        $this->assertSame('(67) 98888-7766', $frete['telefone_contato']);
        $this->assertSame('Porteira do Cedro', $frete['embarque']);
        $this->assertSame('Fazenda Alegria', $frete['fazenda']);
        $this->como($perdedor->usuario_id)->getJson("/api/motorista/fretes/{$ordem->id}")->assertStatus(422);
    }

    public function test_aceitar_o_lance_de_outro_pedido_ou_retirado_ou_de_motorista_reprovado_e_recusado(): void
    {
        $m = $this->motoristaAprovado();
        $svc = app(PropostaFreteService::class);
        $a = $this->pedirFrete($this->dono, $this->fazenda, 'a');
        $b = $this->pedirFrete($this->dono, $this->fazenda, 'b', ['cabecas' => 25]);
        $la = $svc->darLance($m->usuario_id, $a->id, 4900.00, 'ka')['proposta'];

        $erro = fn (callable $f) => (function () use ($f) {
            try {
                $f();
            } catch (DomainException $e) {
                return $e->getMessage();
            }

            return null;
        })();

        $this->assertSame('Este lance não existe neste pedido.', $erro(fn () => $svc->aceitarProposta($this->dono, $b->id, $la->id, '2026-12-31')));

        $svc->retirar($m->usuario_id, $la->id);
        $this->assertSame('Este lance foi retirado pelo motorista.', $erro(fn () => $svc->aceitarProposta($this->dono, $a->id, $la->id, '2026-12-31')));

        $lb = $svc->darLance($m->usuario_id, $b->id, 5120.00, 'kb')['proposta'];
        // Reprovado depois do lance: o lance já foi recusado junto; a frase é a do lance que não vale mais.
        app(MotoristaService::class)->reprovar($m->id, 'Documento vencido');
        $this->assertSame('Este lance não vale mais.', $erro(fn () => $svc->aceitarProposta($this->dono, $b->id, $lb->id, '2026-12-31')));
        $this->assertSame('aguardando_lance', $b->fresh()->status);
    }

    /** FR1: o dia é o da fazenda (São Paulo, UTC-3). Às 23h30 do dia 27 já é dia 28 em UTC, e o pedido para o dia 27 ainda se contrata. */
    public function test_contratar_vale_ate_o_fim_do_dia_do_pedido_e_no_dia_seguinte_recusa_sem_efeito(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00', 'America/Sao_Paulo'));
        try {
            $m = $this->motoristaAprovado();
            $svc = app(PropostaFreteService::class);
            $noDia = $this->pedirFrete($this->dono, $this->fazenda, 'no-dia', ['data_desejada' => '2026-12-27']);
            $passou = $this->pedirFrete($this->dono, $this->fazenda, 'passou', ['data_desejada' => '2026-12-26', 'cabecas' => 25]);
            $amanha = $this->pedirFrete($this->dono, $this->fazenda, 'amanha', ['data_desejada' => '2026-12-28', 'cabecas' => 31]);
            $lanceNoDia = $svc->darLance($m->usuario_id, $noDia->id, 4900.00, 'k1')['proposta'];
            $lancePassou = $svc->darLance($m->usuario_id, $passou->id, 5120.00, 'k2')['proposta'];
            $lanceAmanha = $svc->darLance($m->usuario_id, $amanha->id, 5300.00, 'k3')['proposta'];

            Carbon::setTestNow(Carbon::parse('2026-12-27 23:30:00', 'America/Sao_Paulo'));
            $aceitar = fn ($ordem, $lance) => $this->como($this->dono)->postJson("/api/ordens-frete/{$ordem->id}/aceitar-proposta", ['proposta_id' => $lance->id, 'vencimento' => '2027-01-15']);

            $eventos = DB::table('eventos_dominio')->count();
            $aceitar($passou, $lancePassou)->assertStatus(422)
                ->assertJsonPath('mensagem', 'A data deste pedido já passou, e ninguém foi contratado. Cancele o pedido ou peça de novo.');
            $this->assertSame('aguardando_lance', $passou->fresh()->status);
            $this->assertSame('pendente', $lancePassou->fresh()->status);
            $this->assertSame(0, DB::table('obrigacoes_financeiras')->count());
            $this->assertSame($eventos, DB::table('eventos_dominio')->count());

            $aceitar($noDia, $lanceNoDia)->assertSuccessful();
            $aceitar($amanha, $lanceAmanha)->assertSuccessful();
            $this->assertSame('aceita', $noDia->fresh()->status);
            $this->assertSame('aceita', $amanha->fresh()->status);

            // O reenvio da contratação feita no dia responde igual depois que a data passa.
            Carbon::setTestNow(Carbon::parse('2026-12-28 08:00:00', 'America/Sao_Paulo'));
            $this->assertTrue($svc->aceitarProposta($this->dono, $noDia->id, $lanceNoDia->id, '2027-01-15')['reenvio_detectado']);
            $this->assertSame(1, DB::table('obrigacoes_financeiras')->where('ordem_frete_id', $noDia->id)->count());
        } finally {
            Carbon::setTestNow();
        }
    }
}
