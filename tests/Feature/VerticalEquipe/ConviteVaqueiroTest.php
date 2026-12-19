<?php

namespace Tests\Feature\VerticalEquipe;

use App\Models\Convite;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\MotoristaService;
use App\Support\Genero;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * Pacote 7 (LVQ2, VC2 = A, VC3 = A): o convite do vaqueiro, as recusas de "uma conta, um papel" (FRC1), o vaqueiro em duas fazendas,
 * tirar, sair e a frase do "tornar produtor". Valores diferentes entre si (R3).
 */
class ConviteVaqueiroTest extends TestCase
{
    use ApoioDaEquipe, RefreshDatabase;

    private Usuario $ana;

    private Usuario $zeca;

    private Fazenda $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        Mail::fake();
        $this->ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $this->zeca = $this->gente('José Pereira', 'jose.pereira@exemplo.test', Genero::MASCULINO);
        $this->fazenda = $this->fazendaDaDona($this->ana);
    }

    private function convidarVaqueiro(array $troca = [])
    {
        return $this->postJson("/api/fazendas/{$this->fazenda->id}/convites", $troca + ['nome' => 'José Pereira', 'email' => 'jose.pereira@exemplo.test', 'papel' => 'vaqueiro', 'chave_idempotencia' => 'convite-jose-1']);
    }

    private function aceitar(string $token)
    {
        return $this->postJson('/api/convites/aceitar', ['token' => $token]);
    }

    private function conviteDe(Fazenda $fazenda, Usuario $dono, string $papel, string $email = 'jose.pereira@exemplo.test'): string
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($fazenda, $dono, $email, $token, ['papel' => $papel, 'nome' => 'José Pereira']);

        return $token;
    }

    public function test_o_dono_convida_como_vaqueiro_e_o_convite_guarda_o_papel(): void
    {
        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->convidarVaqueiro());
        $efeitos->exatamente(['convites' => 1], ['convite_enviado'], 'convidar o vaqueiro');
        $efeitos->retorno->assertCreated()->assertJsonPath('convite.papel', 'vaqueiro');
        $this->assertSame('vaqueiro', Convite::sole()->papel);
    }

    public function test_o_papel_do_convite_so_aceita_dono_gerente_ou_vaqueiro(): void
    {
        $this->como($this->ana)->convidarVaqueiro(['papel' => 'peao'])->assertStatus(422)->assertJsonPath('errors.papel.0', 'Escolha o papel.');
        $this->assertSame(0, Convite::count());
    }

    public function test_so_o_dono_convida_vaqueiro_o_gerente_nao(): void
    {
        $beto = $this->gente('Beto Lima', 'beto.lima@exemplo.test');
        $this->papelDe($beto, $this->fazenda, 'gerente');

        $this->assertRecusaUniforme($this->como($beto)->convidarVaqueiro(), 'o gerente convidando');
        $this->assertSame(0, Convite::count());
    }

    public function test_aceitar_o_convite_de_vaqueiro_cria_o_papel_e_o_evento(): void
    {
        $token = $this->conviteDe($this->fazenda, $this->ana, 'vaqueiro');

        $efeitos = Efeitos::de(fn () => $this->como($this->zeca)->aceitar($token));
        $efeitos->exatamente(['papeis' => 1], ['membro_entrou'], 'aceitar como vaqueiro');
        $efeitos->retorno->assertOk()->assertJsonPath('fazenda.papel', 'vaqueiro');

        $papel = Papel::where('usuario_id', $this->zeca->id)->sole();
        $this->assertSame([$this->fazenda->id, 'vaqueiro', $this->ana->id], [$papel->fazenda_id, $papel->papel, $papel->concedido_por_id]);
        $this->assertSame('vaqueiro', EventoDominio::where('tipo', 'membro_entrou')->sole()->payload['papel']);
    }

    public function test_o_vaqueiro_aceita_o_convite_de_vaqueiro_de_outra_fazenda(): void
    {
        $rui = $this->gente('Rui Alves', 'rui.alves@exemplo.test');
        $santa = $this->fazendaDaDona($rui, 'Fazenda Santa Rita', 'MT', '11144477735');
        $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');
        $token = $this->conviteDe($santa, $rui, 'vaqueiro');

        $this->como($this->zeca)->aceitar($token)->assertOk()->assertJsonPath('fazenda.papel', 'vaqueiro');
        $this->assertSame(2, Papel::ativos()->where('usuario_id', $this->zeca->id)->count());
    }

    public function test_a_conta_de_vaqueiro_nao_aceita_convite_de_gerente_nem_de_produtor(): void
    {
        $rui = $this->gente('Rui Alves', 'rui.alves@exemplo.test');
        $santa = $this->fazendaDaDona($rui, 'Fazenda Santa Rita', 'MT', '11144477735');
        $this->papelDe($this->zeca, $santa, 'vaqueiro');

        foreach (['gerente' => 'gerente', 'dono' => 'produtor'] as $papel => $dito) {
            $token = $this->conviteDe($this->fazenda, $this->ana, $papel);
            $efeitos = Efeitos::de(fn () => $this->como($this->zeca)->aceitar($token));
            $efeitos->nadaNovo("o vaqueiro aceitando como {$papel}");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', "Esta conta é de vaqueiro da Fazenda Santa Rita e não entra como {$dito} em outra fazenda. Aceite o convite com outro e-mail.");
            $this->assertSame('pendente', Convite::where('token_hash', hash('sha256', $token))->sole()->situacao);
        }
    }

    public function test_a_conta_dona_e_a_conta_de_gerente_nao_aceitam_convite_de_vaqueiro(): void
    {
        $rui = $this->gente('Rui Alves', 'rui.alves@exemplo.test');
        $santa = $this->fazendaDaDona($rui, 'Fazenda Santa Rita', 'MT', '11144477735');
        $bia = $this->gente('Bia Costa', 'bia.costa@exemplo.test');
        $this->papelDe($bia, $this->fazenda, 'gerente');

        $tokenDoRui = $this->conviteDe($this->fazenda, $this->ana, 'vaqueiro', 'rui.alves@exemplo.test');
        $efeitos = Efeitos::de(fn () => $this->como($rui)->aceitar($tokenDoRui));
        $efeitos->nadaNovo('a dona aceitando como vaqueiro');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é dona da Fazenda Santa Rita e não entra como vaqueiro em outra fazenda. Aceite o convite com outro e-mail.');

        $tokenDaBia = $this->conviteDe($santa, $rui, 'vaqueiro', 'bia.costa@exemplo.test');
        $efeitos = Efeitos::de(fn () => $this->como($bia)->aceitar($tokenDaBia));
        $efeitos->nadaNovo('o gerente aceitando como vaqueiro');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda Boa Esperança e não entra como vaqueiro em outra fazenda. Aceite o convite com outro e-mail.');
    }

    public function test_a_conta_de_motorista_nao_aceita_convite_de_vaqueiro(): void
    {
        Motorista::create(['usuario_id' => $this->zeca->id, 'documento' => '52998224725', 'status' => 'aprovado']);
        $token = $this->conviteDe($this->fazenda, $this->ana, 'vaqueiro');

        $efeitos = Efeitos::de(fn () => $this->como($this->zeca)->aceitar($token));
        $efeitos->nadaNovo('o motorista aceitando como vaqueiro');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de motorista e não entra na equipe de uma fazenda. Aceite o convite com outro e-mail.');
    }

    public function test_a_conta_de_vaqueiro_nao_cria_fazenda_e_nada_nasce(): void
    {
        $rui = $this->gente('Rui Alves', 'rui.alves@exemplo.test');
        $santa = $this->fazendaDaDona($rui, 'Fazenda Santa Rita', 'MT', '11144477735');
        $this->papelDe($this->zeca, $santa, 'vaqueiro');
        $antes = Fazenda::count();

        $efeitos = Efeitos::de(fn () => $this->como($this->zeca)->postJson('/api/fazendas', ['nome' => 'Fazenda do José', 'estado' => 'GO', 'documento' => '39053344705', 'chave_idempotencia' => 'fazenda-do-jose']));
        $efeitos->nadaNovo('o vaqueiro criando fazenda');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de vaqueiro e não cria fazenda. Crie a fazenda com outro e-mail.');
        $this->assertSame($antes, Fazenda::count());
    }

    public function test_o_vaqueiro_nao_se_cadastra_como_motorista(): void
    {
        $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');

        try {
            app(MotoristaService::class)->cadastrar($this->zeca->id, ['documento' => '52998224725', 'cnh' => '12345678901', 'placa' => 'abc-1d23', 'telefone' => '(67) 99123-4567', 'cidade' => 'Campo Grande', 'uf' => 'ms']);
            $this->fail('deveria recusar');
        } catch (DomainException $erro) {
            $this->assertSame('Esta conta é da Fazenda Boa Esperança e não se cadastra como motorista. Faça o cadastro de motorista com outro e-mail.', $erro->getMessage());
        }
        $this->assertSame(0, Motorista::where('usuario_id', $this->zeca->id)->count());
    }

    public function test_tirar_o_vaqueiro_encerra_o_papel_e_corta_o_acesso(): void
    {
        $papel = $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->postJson("/api/fazendas/{$this->fazenda->id}/equipe/{$papel->id}/tirar"));
        $efeitos->exatamente([], ['membro_tirado'], 'tirar o vaqueiro');
        $efeitos->retorno->assertOk();

        $papel->refresh();
        $this->assertNull($papel->ativo);
        $this->assertSame('tirado', $papel->motivo_encerramento);
        $this->assertRecusaUniforme($this->como($this->zeca)->getJson('/api/campo/animais?fazenda_id='.$this->fazenda->id), 'o vaqueiro tirado');
    }

    public function test_tornar_produtor_o_vaqueiro_recusa_com_a_frase_nova(): void
    {
        $papel = $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');

        $efeitos = Efeitos::de(fn () => $this->como($this->ana)->postJson("/api/fazendas/{$this->fazenda->id}/equipe/{$papel->id}/tornar-dono"));
        $efeitos->nadaNovo('tornar produtor o vaqueiro');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Só o gerente se torna produtor por aqui.');
        $this->assertSame('vaqueiro', $papel->fresh()->papel);
    }

    public function test_o_vaqueiro_sai_da_fazenda_pela_minha_conta(): void
    {
        $papel = $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');

        $efeitos = Efeitos::de(fn () => $this->como($this->zeca)->postJson("/api/fazendas/{$this->fazenda->id}/sair"));
        $efeitos->exatamente([], ['membro_saiu'], 'o vaqueiro sai');
        $efeitos->retorno->assertOk();

        $papel->refresh();
        $this->assertNull($papel->ativo);
        $this->assertSame(['saiu', $this->zeca->id], [$papel->motivo_encerramento, $papel->encerrado_por_id]);
    }

    public function test_a_equipe_lista_o_vaqueiro_com_o_papel(): void
    {
        $this->papelDe($this->zeca, $this->fazenda, 'vaqueiro');

        $resposta = $this->como($this->ana)->getJson("/api/fazendas/{$this->fazenda->id}/equipe")->assertOk();
        $this->assertContains('vaqueiro', collect($resposta->json('pessoas'))->pluck('papel')->all());
    }
}
