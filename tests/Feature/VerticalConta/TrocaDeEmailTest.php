<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\ConfirmeEmailNovo;
use App\Mail\EmailTrocado;
use App\Models\EventoConta;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Troca de e-mail com confirmação (DA6 e DA7): o e-mail novo só vale depois do link, o antigo recebe o aviso,
 * o repetido recusa e quem pegou o e-mail no meio do caminho vence.
 */
class TrocaDeEmailTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const ATUAL = 'senha-antiga-1';

    private const MENSAGEM_LINK = 'Este link não vale mais. Peça um novo.';

    private Usuario $ana;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', self::ATUAL);
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        Sanctum::actingAs($this->ana, ['*']);
    }

    private function pedir(string $novo = 'ana.lima@exemplo.test', string $senha = self::ATUAL)
    {
        return $this->postJson('/api/conta/email', ['email_novo' => $novo, 'senha_atual' => $senha]);
    }

    private function confirmar(string $token)
    {
        return $this->comoSite()->postJson('/api/auth/confirmar-email', ['token' => $token]);
    }

    private function entrar(string $email, string $senha)
    {
        return $this->comoSite()->postJson('/api/auth/login', ['identificador' => $email, 'senha' => $senha]);
    }

    public function test_a_troca_pede_a_senha_atual(): void
    {
        $this->pedir(senha: 'senha-errada-77')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Senha atual incorreta.');

        $this->assertSame(0, LinkDaConta::count());
        $this->assertSame(0, EventoConta::count());
        Mail::assertNothingSent();
    }

    public function test_recusa_email_de_outra_conta_o_mesmo_email_e_o_que_nao_e_email(): void
    {
        $this->pedir('bia.campos@exemplo.test')->assertStatus(422)->assertJsonPath('mensagem', 'Este e-mail já é usado por outra conta.');
        $this->pedir('  BIA.Campos@Exemplo.test ')->assertStatus(422)->assertJsonPath('mensagem', 'Este e-mail já é usado por outra conta.');
        $this->pedir('ana.ribeiro@exemplo.test')->assertStatus(422)->assertJsonPath('mensagem', 'Este já é o seu e-mail.');
        $this->pedir('ANA.RIBEIRO@exemplo.test')->assertStatus(422)->assertJsonPath('mensagem', 'Este já é o seu e-mail.');
        $this->pedir('isto-nao-e-email')->assertStatus(422)->assertJsonPath('mensagem', 'Informe um e-mail válido.');

        $this->assertSame(0, LinkDaConta::count());
        Mail::assertNothingSent();
    }

    public function test_pedir_manda_o_link_ao_endereco_novo_e_nada_muda_antes_dele(): void
    {
        $this->pedir('Ana.Lima@Exemplo.test')->assertOk()->assertJsonPath('email_enviado', true);

        Mail::assertSent(ConfirmeEmailNovo::class, 1);
        Mail::assertSent(ConfirmeEmailNovo::class, function (ConfirmeEmailNovo $mail) {
            $mail->assertSeeInText('Olá, Ana.');
            $mail->assertSeeInText('no lugar de an***@exemplo.test');
            $mail->assertSeeInText('O link vale por 24 horas; até lá, você continua entrando com o e-mail antigo.');
            $this->assertStringContainsString('/confirmar-email#t=', $mail->link);

            return $mail->hasTo('ana.lima@exemplo.test') && $mail->hasSubject('Confirme o seu e-mail novo no Bovino');
        });

        $link = LinkDaConta::sole();
        $this->assertSame('trocar_email', $link->finalidade);
        $this->assertSame('ana.lima@exemplo.test', $link->email_destino);
        $this->assertEqualsWithDelta(now()->addHours(24)->timestamp, $link->expira_em->timestamp, 5);
        $evento = EventoConta::sole();
        $this->assertSame('troca_de_email_pedida', $evento->tipo);
        $this->assertSame(['email' => 'ana.lima@exemplo.test'], $evento->dados);

        // Antes do link: o e-mail antigo continua valendo e o novo não entra.
        $this->assertSame('ana.ribeiro@exemplo.test', $this->ana->fresh()->email);
        $this->entrar('ana.ribeiro@exemplo.test', self::ATUAL)->assertOk();
        $this->entrar('ana.lima@exemplo.test', self::ATUAL)->assertStatus(422)->assertJsonPath('mensagem', 'Credenciais inválidas.');

        Sanctum::actingAs($this->ana, ['*']);
        $conta = $this->getJson('/api/conta')->assertOk();
        $conta->assertJsonPath('troca_de_email.email', 'ana.lima@exemplo.test');
        $this->assertNotEmpty($conta->json('troca_de_email.expira_em'));
        $conta->assertJsonPath('historico.0.texto', 'Troca de e-mail pedida para ana.lima@exemplo.test');
    }

    public function test_se_o_envio_falha_o_pedido_fica_gravado_e_a_resposta_diz_que_nao_saiu(): void
    {
        $gerente = new MailManager($this->app);
        $gerente->extend('quebrado', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Resend fora do ar.');
            }

            public function __toString(): string
            {
                return 'quebrado';
            }
        });
        Mail::swap($gerente);
        config(['mail.default' => 'quebrado', 'mail.mailers.quebrado' => ['transport' => 'quebrado']]);

        $this->pedir()->assertOk()->assertJsonPath('email_enviado', false);

        $this->assertSame(1, LinkDaConta::where('finalidade', 'trocar_email')->count());
        $this->assertSame('troca_de_email_pedida', EventoConta::sole()->tipo);
    }

    public function test_um_pedido_novo_invalida_o_anterior(): void
    {
        $this->pedir('ana.primeira@exemplo.test')->assertOk();
        $primeiro = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.primeira@exemplo.test');
        $this->pedir('ana.segunda@exemplo.test')->assertOk();
        $segundo = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.segunda@exemplo.test');

        $this->confirmar($primeiro)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->confirmar($segundo)->assertOk()->assertJsonPath('email', 'ana.segunda@exemplo.test');
        $this->assertSame('ana.segunda@exemplo.test', $this->ana->fresh()->email);
    }

    public function test_o_link_troca_confirma_avisa_o_antigo_e_invalida_os_outros_links_de_troca(): void
    {
        $this->pedir('ana.lima@exemplo.test')->assertOk();
        $token = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@exemplo.test');
        $this->ana->forceFill(['email_confirmado_em' => null])->save();
        // Um link de troca de outra tentativa, ainda aberto.
        $outro = LinkDaConta::create([
            'usuario_id' => $this->ana->id, 'finalidade' => 'trocar_email', 'email_destino' => 'ana.outra@exemplo.test',
            'token_hash' => hash('sha256', 'outro-token-aberto'), 'expira_em' => now()->addHours(5),
        ]);

        $this->travelTo(now()->setTimezone('UTC')->setDate(2026, 12, 3)->setTime(12, 12));
        $this->confirmar($token)
            ->assertOk()
            ->assertJsonPath('finalidade', 'trocar_email')
            ->assertJsonPath('email', 'ana.lima@exemplo.test');

        $ana = $this->ana->fresh();
        $this->assertSame('ana.lima@exemplo.test', $ana->email);
        $this->assertNotNull($ana->email_confirmado_em);
        $this->assertNotNull($outro->fresh()->invalidado_em);

        $evento = EventoConta::where('tipo', 'email_trocado')->sole();
        $this->assertSame(['antes' => 'ana.ribeiro@exemplo.test', 'depois' => 'ana.lima@exemplo.test'], $evento->dados);

        Mail::assertSent(EmailTrocado::class, 1);
        Mail::assertSent(EmailTrocado::class, function (EmailTrocado $mail) {
            $mail->assertSeeInText('A partir de agora, a sua conta do Bovino entra com an***@exemplo.test, e não mais com este endereço.');
            $mail->assertSeeInText('A troca foi confirmada em 03/12/2026, às 09:12.');
            $mail->assertDontSeeInText('ana.lima@exemplo.test');

            return $mail->hasTo('ana.ribeiro@exemplo.test') && $mail->hasSubject('O e-mail da sua conta Bovino foi trocado');
        });

        // Entra com o e-mail novo e a mesma senha; o antigo deixou de valer.
        $this->entrar('ana.lima@exemplo.test', self::ATUAL)->assertOk();
        $this->entrar('ana.ribeiro@exemplo.test', self::ATUAL)->assertStatus(422);
        // Link gasto: segunda vez, não.
        $this->confirmar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
    }

    public function test_confirmar_nao_abre_sessao(): void
    {
        $this->pedir()->assertOk();
        $token = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@exemplo.test');

        $resposta = $this->confirmar($token)->assertOk();

        $resposta->assertJsonMissingPath('usuario');
        $resposta->assertJsonMissingPath('token');
        $this->assertGuest('web');
        $this->comoSite()->getJson('/api/auth/eu')->assertStatus(401);
    }

    public function test_outra_conta_pegou_o_email_no_meio_do_caminho(): void
    {
        $this->pedir('ana.lima@exemplo.test')->assertOk();
        $token = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@exemplo.test');
        $this->bia->forceFill(['email' => 'ana.lima@exemplo.test'])->save();

        $this->confirmar($token)
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este e-mail passou a ser usado por outra conta. A troca não foi feita.');

        $this->assertSame('ana.ribeiro@exemplo.test', $this->ana->fresh()->email);
        $this->assertSame('ana.lima@exemplo.test', $this->bia->fresh()->email);
        $this->assertSame(0, EventoConta::where('tipo', 'email_trocado')->count());
        Mail::assertNotSent(EmailTrocado::class);
        // O link foi gasto.
        $this->confirmar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
    }

    public function test_cancelar_invalida_o_link_e_grava(): void
    {
        $this->pedir('ana.lima@exemplo.test')->assertOk();
        $token = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@exemplo.test');

        $this->postJson('/api/conta/email/cancelar')->assertOk();

        $this->assertNotNull(LinkDaConta::sole()->invalidado_em);
        $evento = EventoConta::where('tipo', 'troca_de_email_cancelada')->sole();
        $this->assertSame(['email' => 'ana.lima@exemplo.test'], $evento->dados);
        $this->getJson('/api/conta')->assertJsonPath('troca_de_email', null)->assertJsonPath('historico.0.texto', 'Troca de e-mail cancelada');
        $this->confirmar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertSame('ana.ribeiro@exemplo.test', $this->ana->fresh()->email);
    }

    public function test_cancelar_sem_troca_pendente_recusa_e_nao_grava(): void
    {
        $this->postJson('/api/conta/email/cancelar')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Não há troca de e-mail para cancelar.');

        $this->assertSame(0, EventoConta::count());
    }

    public function test_o_link_vence_em_24_horas(): void
    {
        $this->pedir()->assertOk();
        $token = $this->tokenDoEmail(ConfirmeEmailNovo::class, 'ana.lima@exemplo.test');

        $this->travelTo(now()->addHours(24)->addMinute());

        $this->confirmar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertSame('ana.ribeiro@exemplo.test', $this->ana->fresh()->email);
        Sanctum::actingAs($this->ana, ['*']);
        $this->getJson('/api/conta')->assertJsonPath('troca_de_email', null);
    }

    public function test_uma_pessoa_nao_pede_a_troca_de_outra(): void
    {
        $this->postJson('/api/conta/email', ['email_novo' => 'ana.lima@exemplo.test', 'senha_atual' => self::ATUAL, 'usuario_id' => $this->bia->id])->assertOk();

        $this->assertSame(1, LinkDaConta::where('usuario_id', $this->ana->id)->count());
        $this->assertSame(0, LinkDaConta::where('usuario_id', $this->bia->id)->count());
        $this->assertSame(0, EventoConta::where('usuario_id', $this->bia->id)->count());
    }
}
