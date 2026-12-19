<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Mail\LanceNaoEscolhido;
use App\Mail\MotoristaContratado;
use App\Mail\NovoLanceNoFrete;
use App\Mail\PedidoDeFreteCancelado;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConfiguracaoPlataformaService;
use App\Services\OrdemFreteService;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/** Os e-mails do frete (desenho 17; FM2, FM3, FM5, FM6): quem recebe, o que diz e que a falha de envio nunca desfaz o fato. */
class EmailsDoFreteTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private Fazenda $fazenda;

    private Usuario $dono;

    private Usuario $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        $this->dono = Usuario::create(['nome' => 'José', 'email' => 'jose@fazenda.com']);
        $this->gerente = Usuario::create(['nome' => 'Marta', 'email' => 'marta@fazenda.com']);
        Papel::create(['usuario_id' => $this->dono->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'gerente']);
        app(ConfiguracaoPlataformaService::class)->definirComissaoFrete(Usuario::create(['nome' => 'Admin', 'eh_administrador' => true])->id, 10.0);
        Mail::fake();
    }

    public function test_o_novo_lance_vai_para_quem_pediu_o_frete_e_so_ele(): void
    {
        $m = $this->motoristaAprovado('Carlos Frota');
        $ordem = $this->pedirFrete($this->gerente->id, $this->fazenda->id, 'p1');

        app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1');

        Mail::assertSent(NovoLanceNoFrete::class, 1);
        Mail::assertSent(NovoLanceNoFrete::class, fn ($e) => $e->hasTo('marta@fazenda.com') && ! $e->hasTo('jose@fazenda.com') && str_contains($e->render(), 'Carlos Frota') && str_contains($e->render(), 'R$ 4.900,00'));
    }

    public function test_se_quem_pediu_saiu_da_equipe_o_lance_vai_para_os_donos(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->gerente->id, $this->fazenda->id, 'p1');
        Papel::where('usuario_id', $this->gerente->id)->update(['ativo' => false, 'encerrado_em' => now()]);

        app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 5300.00, 'k1');

        Mail::assertSent(NovoLanceNoFrete::class, fn ($e) => $e->hasTo('jose@fazenda.com') && ! $e->hasTo('marta@fazenda.com'));
    }

    public function test_o_reenvio_do_lance_nao_manda_outro_email(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono->id, $this->fazenda->id, 'p1');

        app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1');
        app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1');

        Mail::assertSent(NovoLanceNoFrete::class, 1);
    }

    public function test_contratar_avisa_o_contratado_com_o_telefone_o_embarque_e_o_valor_e_os_outros_nao_escolhidos(): void
    {
        $contratado = $this->motoristaAprovado('Carlos Frota');
        $perdedor = $this->motoristaAprovado('Pedro Estrada');
        $ordem = $this->pedirFrete($this->dono->id, $this->fazenda->id, 'p1', ['telefone_contato' => '(67) 99812-3456', 'embarque' => 'Curral da MS-080, km 32']);
        $svc = app(PropostaFreteService::class);
        $vence = $svc->darLance($contratado->usuario_id, $ordem->id, 5480.00, 'a1')['proposta'];
        $svc->darLance($perdedor->usuario_id, $ordem->id, 5120.00, 'b1');

        $svc->aceitarProposta($this->dono->id, $ordem->id, $vence->id, '2027-01-20');

        Mail::assertSent(MotoristaContratado::class, 1);
        Mail::assertSent(MotoristaContratado::class, function ($e) use ($contratado) {
            $html = $e->render();

            return $e->hasTo($contratado->usuario->email) && str_contains($html, 'Fazenda Alegria') && str_contains($html, 'R$ 5.480,00')
                && str_contains($html, '(67) 99812-3456') && str_contains($html, 'Curral da MS-080, km 32');
        });
        Mail::assertSent(LanceNaoEscolhido::class, 1);
        Mail::assertSent(LanceNaoEscolhido::class, fn ($e) => $e->hasTo($perdedor->usuario->email) && ! str_contains($e->render(), '99812'));

        // O reenvio da contratação não avisa de novo.
        $svc->aceitarProposta($this->dono->id, $ordem->id, $vence->id, '2027-01-20');
        Mail::assertSent(MotoristaContratado::class, 1);
    }

    public function test_cancelar_o_pedido_avisa_quem_tinha_lance_pendente(): void
    {
        $a = $this->motoristaAprovado();
        $b = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono->id, $this->fazenda->id, 'p1');
        app(PropostaFreteService::class)->darLance($a->usuario_id, $ordem->id, 4900.00, 'a1');
        app(PropostaFreteService::class)->darLance($b->usuario_id, $ordem->id, 5300.00, 'b1');

        app(OrdemFreteService::class)->cancelar($this->dono->id, $ordem->id);

        Mail::assertSent(PedidoDeFreteCancelado::class, 2);
        Mail::assertSent(PedidoDeFreteCancelado::class, fn ($e) => $e->hasTo($a->usuario->email));
        Mail::assertSent(PedidoDeFreteCancelado::class, fn ($e) => $e->hasTo($b->usuario->email));
    }

    public function test_a_falha_do_envio_so_deixa_uma_linha_no_registro_e_o_fato_fica(): void
    {
        $m = $this->motoristaAprovado();
        $ordem = $this->pedirFrete($this->dono->id, $this->fazenda->id, 'p1');

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp fora do ar'));
        Log::shouldReceive('warning')->atLeast()->once()->withArgs(fn ($m) => str_contains($m, 'Falha ao enviar o e-mail NovoLanceNoFrete'));

        $lance = app(PropostaFreteService::class)->darLance($m->usuario_id, $ordem->id, 4900.00, 'k1')['proposta'];

        $this->assertSame('pendente', $lance->fresh()->status);
    }
}
