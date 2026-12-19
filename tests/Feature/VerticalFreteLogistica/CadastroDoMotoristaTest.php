<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Mail\MotoristaAprovado;
use App\Mail\MotoristaReprovado;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\MotoristaService;
use App\Services\PropostaFreteService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/** O cadastro "Sou motorista" (DE15, FM6 = A, FM7 = A): o que se confere, a aprovação e a reprovação com motivo, e o reenvio do reprovado. */
class CadastroDoMotoristaTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private function dados(array $troca = []): array
    {
        return $troca + ['documento' => $this->cpfValido(7), 'cnh' => '12345678901', 'placa' => 'abc-1d23', 'telefone' => '(67) 99123-4567', 'cidade' => 'Campo Grande', 'uf' => 'ms'];
    }

    public function test_o_cadastro_guarda_os_numeros_limpos_a_placa_em_maiuscula_e_nasce_pendente(): void
    {
        $conta = $this->contaDeMotorista('Carlos');

        $m = app(MotoristaService::class)->cadastrar($conta->id, $this->dados());

        $this->assertSame('pendente', $m->status);
        $this->assertSame('ABC1D23', $m->placa);
        $this->assertSame('67991234567', $m->telefone);
        $this->assertSame('MS', $m->uf);
        $this->assertDatabaseHas('eventos_conta', ['usuario_id' => $conta->id, 'tipo' => 'motorista_cadastrado']);
    }

    public function test_cada_recusa_do_cadastro_diz_o_que_confere_e_nada_nasce(): void
    {
        $casos = [
            ['O CPF não confere. Confira os números.', ['documento' => '11111111111']],
            ['A CNH tem 11 números.', ['cnh' => '123']],
            ['A placa tem de ser como ABC-1D23 ou ABC1D23.', ['placa' => 'ZZ-99']],
            ['O telefone precisa ter o DDD e o número.', ['telefone' => '99123']],
            ['Informe a cidade e o estado.', ['uf' => 'XX']],
            ['Informe a cidade e o estado.', ['cidade' => '']],
        ];
        $conta = $this->contaDeMotorista();
        foreach ($casos as [$frase, $troca]) {
            try {
                app(MotoristaService::class)->cadastrar($conta->id, $this->dados($troca));
                $this->fail("deveria recusar: {$frase}");
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }
        $this->assertSame(0, Motorista::count());
    }

    public function test_e_preciso_ter_confirmado_o_email(): void
    {
        $conta = Usuario::create(['nome' => 'Sem confirmar', 'email' => 'sem@frota.com']);

        $this->expectExceptionMessage('Confirme o seu e-mail para se cadastrar como motorista.');
        app(MotoristaService::class)->cadastrar($conta->id, $this->dados());
    }

    public function test_conta_de_fazenda_nao_se_cadastra_como_motorista_fm7(): void
    {
        $conta = $this->contaDeMotorista();
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        Papel::create(['usuario_id' => $conta->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);

        try {
            app(MotoristaService::class)->cadastrar($conta->id, $this->dados());
            $this->fail('deveria recusar');
        } catch (DomainException $e) {
            $this->assertSame('Esta conta é da Fazenda Alegria e não se cadastra como motorista. Faça o cadastro de motorista com outro e-mail.', $e->getMessage());
        }
        $this->assertSame(0, Motorista::count());
    }

    public function test_o_segundo_cadastro_da_mesma_conta_e_recusado(): void
    {
        $conta = $this->contaDeMotorista();
        app(MotoristaService::class)->cadastrar($conta->id, $this->dados());

        $this->expectExceptionMessage('Você já enviou o cadastro de motorista.');
        app(MotoristaService::class)->cadastrar($conta->id, $this->dados(['documento' => $this->cpfValido(9)]));
    }

    public function test_aprovar_avisa_o_motorista_e_aprovar_de_novo_nao_manda_outro_email(): void
    {
        Mail::fake();
        $m = $this->motoristaPendente('Carlos');

        app(MotoristaService::class)->aprovar($m->id);
        app(MotoristaService::class)->aprovar($m->id);

        $this->assertSame('aprovado', $m->fresh()->status);
        Mail::assertSent(MotoristaAprovado::class, 1);
        $this->assertDatabaseHas('eventos_conta', ['usuario_id' => $m->usuario_id, 'tipo' => 'motorista_aprovado']);
    }

    public function test_reprovar_pede_o_motivo_guarda_e_manda_por_email_e_o_reprovado_reenvia_pendente(): void
    {
        Mail::fake();
        $m = $this->motoristaPendente('Carlos');

        foreach (['  ' => 'Diga o motivo: o motorista o recebe por e-mail para corrigir o cadastro.', str_repeat('a', 201) => 'O motivo tem até 200 letras.'] as $motivo => $frase) {
            try {
                app(MotoristaService::class)->reprovar($m->id, (string) $motivo);
                $this->fail('deveria recusar');
            } catch (DomainException $e) {
                $this->assertSame($frase, $e->getMessage());
            }
        }
        app(MotoristaService::class)->reprovar($m->id, 'A CNH enviada está vencida');

        $this->assertSame('reprovado', $m->fresh()->status);
        $this->assertSame('A CNH enviada está vencida', $m->fresh()->motivo_reprovacao);
        Mail::assertSent(MotoristaReprovado::class, fn ($e) => $e->hasTo($m->usuario->email));

        // FM6 = A: o reprovado corrige e reenvia; volta a pendente, sem o motivo.
        app(MotoristaService::class)->cadastrar($m->usuario_id, $this->dados(['cnh' => '98765432100', 'placa' => 'XYZ9K87']));
        $volta = $m->fresh();
        $this->assertSame('pendente', $volta->status);
        $this->assertNull($volta->motivo_reprovacao);
        $this->assertSame('98765432100', $volta->cnh);
        $this->assertSame(1, Motorista::count(), 'o reenvio atualiza o mesmo cadastro');
    }

    public function test_o_comando_da_agencia_aprova_e_reprova_pelo_email(): void
    {
        Mail::fake();
        $m = $this->motoristaPendente('Carlos');

        $this->artisan('motoristas:reprovar', ['email' => $m->usuario->email, 'motivo' => 'Placa ilegível'])->assertSuccessful();
        $this->assertSame('reprovado', $m->fresh()->status);

        $outra = $this->motoristaPendente('Pedro');
        $this->artisan('motoristas:aprovar', ['email' => $outra->usuario->email])->assertSuccessful();
        $this->assertSame('aprovado', $outra->fresh()->status);

        $this->artisan('motoristas:aprovar', ['email' => 'ninguem@frota.com'])->assertFailed();
    }

    public function test_reprovar_recusa_os_lances_pendentes_do_motorista(): void
    {
        $dono = Usuario::create(['nome' => 'José']);
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $m = $this->motoristaAprovado();
        $a = $this->pedirFrete($dono->id, $fazenda->id, 'p-a');
        $b = $this->pedirFrete($dono->id, $fazenda->id, 'p-b', ['cabecas' => 22]);
        $la = app(PropostaFreteService::class)->darLance($m->usuario_id, $a->id, 4900.00, 'l-a')['proposta'];
        $lb = app(PropostaFreteService::class)->darLance($m->usuario_id, $b->id, 5300.00, 'l-b')['proposta'];

        app(MotoristaService::class)->reprovar($m->id, 'Documento de outra pessoa');

        $this->assertSame('recusada', $la->fresh()->status);
        $this->assertSame('recusada', $lb->fresh()->status);
    }
}
