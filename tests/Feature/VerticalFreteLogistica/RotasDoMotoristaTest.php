<?php

namespace Tests\Feature\VerticalFreteLogistica;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\MotoristaService;
use App\Services\PropostaFreteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MontaFrete;
use Tests\TestCase;

/**
 * As rotas do motorista (DE15, LFR6, INV-029): quem não é motorista aprovado recebe a mesma recusa, que não diz nada do pedido nem
 * confirma que ele existe: sem login, conta sem cadastro, pendente, reprovado e conta de fazenda (dono e gerente).
 */
class RotasDoMotoristaTest extends TestCase
{
    use MontaFrete, RefreshDatabase;

    private const FRASE = 'Seu cadastro de motorista ainda não foi aprovado.';

    private int $pedido;

    private int $lance;

    protected function setUp(): void
    {
        parent::setUp();
        $fazenda = Fazenda::create(['nome' => 'Fazenda Alegria']);
        $dono = Usuario::create(['nome' => 'José']);
        Papel::create(['usuario_id' => $dono->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $this->pedido = $this->pedirFrete($dono->id, $fazenda->id, 'p1')->id;
        $this->lance = app(PropostaFreteService::class)->darLance($this->motoristaAprovado()->usuario_id, $this->pedido, 4900.00, 'k1')['proposta']->id;
    }

    private function como(?Usuario $u): self
    {
        $this->app['auth']->forgetGuards();

        return $u === null ? $this : $this->withHeader('Authorization', 'Bearer '.$u->createToken('t')->plainTextToken);
    }

    /** @return list<array{0: string, 1: string, 2?: array}> */
    private function rotas(): array
    {
        return [
            ['GET', '/api/motorista/fretes-abertos'],
            ['POST', "/api/motorista/fretes-abertos/{$this->pedido}/lances", ['valor' => 4800.00, 'chave_idempotencia' => 'x1']],
            ['POST', '/api/motorista/fretes-abertos/987654/lances', ['valor' => 4800.00, 'chave_idempotencia' => 'x2']],
            ['GET', '/api/motorista/lances'],
            ['POST', "/api/motorista/lances/{$this->lance}/retirar"],
            ['GET', "/api/motorista/fretes/{$this->pedido}"],
        ];
    }

    public function test_sem_login_nenhuma_rota_do_motorista_responde(): void
    {
        foreach (array_merge($this->rotas(), [['GET', '/api/motorista'], ['POST', '/api/motorista/cadastro']]) as $rota) {
            [$metodo, $url, $corpo] = $rota + [2 => []];
            $this->app['auth']->forgetGuards();
            $this->json($metodo, $url, $corpo)->assertStatus(401);
        }
    }

    public function test_quem_nao_e_motorista_aprovado_recebe_a_mesma_recusa_que_nao_diz_nada_do_pedido(): void
    {
        $semCadastro = Usuario::create(['nome' => 'Sem cadastro', 'email' => 'sem@x.com']);
        $pendente = $this->motoristaPendente()->usuario;
        $reprovado = $this->motoristaPendente();
        app(MotoristaService::class)->reprovar($reprovado->id, 'Documento vencido');
        $fazenda = Fazenda::first();
        $dono = Papel::where('papel', 'dono')->firstOrFail()->usuario;
        $gerente = Usuario::create(['nome' => 'Gerente']);
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente']);

        foreach (['sem cadastro' => $semCadastro, 'pendente' => $pendente, 'reprovado' => $reprovado->usuario, 'dono' => $dono, 'gerente' => $gerente] as $quem => $conta) {
            $corpos = [];
            foreach ($this->rotas() as $rota) {
                [$metodo, $url, $corpo] = $rota + [2 => []];
                $r = $this->como($conta)->json($metodo, $url, $corpo);
                $r->assertStatus(403);
                $this->assertSame(['mensagem' => self::FRASE], $r->json(), "{$quem}: {$metodo} {$url}");
                $corpos[] = $r->getContent();
            }
            $this->assertCount(1, array_unique($corpos), "{$quem}: a recusa é a mesma em toda rota, com o pedido que existe e o que não existe");
        }
    }

    public function test_a_conta_pode_ler_o_proprio_cadastro_em_qualquer_situacao(): void
    {
        $pendente = $this->motoristaPendente('Carlos');

        $r = $this->como($pendente->usuario)->getJson('/api/motorista')->assertOk();
        $this->assertSame('pendente', $r->json('motorista.status'));
        $this->assertSame('Carlos', $r->json('motorista.nome'));

        $this->como(Usuario::create(['nome' => 'Sem cadastro']))->getJson('/api/motorista')->assertOk()->assertJsonPath('motorista', null);
    }

    public function test_o_cadastro_pelo_site_aceita_so_a_conta_sem_fazenda_e_responde_as_frases(): void
    {
        $conta = $this->contaDeMotorista('Carlos');
        $corpo = ['documento' => $this->cpfValido(31), 'cnh' => '12345678901', 'placa' => 'ABC1D23', 'telefone' => '67991234567', 'cidade' => 'Dourados', 'uf' => 'MS'];

        $this->como($conta)->postJson('/api/motorista/cadastro', ['cnh' => '1'] + $corpo)->assertStatus(422)->assertJsonPath('mensagem', 'A CNH tem 11 números.');
        $this->como($conta)->postJson('/api/motorista/cadastro', $corpo)->assertStatus(201)->assertJsonPath('motorista.status', 'pendente');
        $this->como($conta)->postJson('/api/motorista/cadastro', $corpo)->assertStatus(422)->assertJsonPath('mensagem', 'Você já enviou o cadastro de motorista.');

        $dono = Papel::where('papel', 'dono')->firstOrFail()->usuario;
        $dono->forceFill(['email_confirmado_em' => now()])->save();
        $this->como($dono)->postJson('/api/motorista/cadastro', ['documento' => $this->cpfValido(32)] + $corpo)->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta conta é da Fazenda Alegria e não se cadastra como motorista. Faça o cadastro de motorista com outro e-mail.');
    }

    public function test_o_eu_traz_a_situacao_do_motorista_para_o_site_mandar_para_a_tela_certa(): void
    {
        $m = $this->motoristaPendente();
        app(MotoristaService::class)->reprovar($m->id, 'A placa não confere com o documento');

        $this->como($m->usuario)->getJson('/api/auth/eu')->assertOk()
            ->assertJsonPath('motorista.status', 'reprovado')->assertJsonPath('motorista.motivo_reprovacao', 'A placa não confere com o documento');
        $this->como(Papel::where('papel', 'dono')->firstOrFail()->usuario)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('motorista', null);
    }
}
