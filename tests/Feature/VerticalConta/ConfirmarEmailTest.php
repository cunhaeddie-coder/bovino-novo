<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\ConfirmeSeuEmail;
use App\Models\EventoConta;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use App\Services\LinkDaContaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Confirmar o e-mail da conta (DA7): pela Minha conta (com login) e pelo link (sem login), e reenviar sem login.
 */
class ConfirmarEmailTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const MENSAGEM_LINK = 'Este link não vale mais. Peça um novo.';

    private Usuario $caio;

    private Usuario $dora;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->caio = $this->pessoa('Caio Dias', 'caio.dias@exemplo.test', 'senha-do-caio-3', confirmado: false);
        $this->dora = $this->pessoa('Dora Melo', 'dora.melo@exemplo.test', 'senha-da-dora-5', confirmado: true);
    }

    public function test_pela_minha_conta_manda_o_link_ao_email_atual(): void
    {
        Sanctum::actingAs($this->caio, ['*']);

        $this->postJson('/api/conta/confirmacao')->assertOk()->assertJsonPath('email_enviado', true);

        Mail::assertSent(ConfirmeSeuEmail::class, 1);
        Mail::assertSent(ConfirmeSeuEmail::class, function (ConfirmeSeuEmail $mail) {
            $mail->assertSeeInText('Olá, Caio.');
            $mail->assertSeeInText('O link vale por 48 horas.');
            $mail->assertSeeInText('Se você não criou uma conta no Bovino, ignore este e-mail');

            return $mail->hasTo('caio.dias@exemplo.test') && $mail->hasSubject('Confirme o seu e-mail no Bovino');
        });
        $link = LinkDaConta::sole();
        $this->assertSame('confirmar_email', $link->finalidade);
        $this->assertSame('caio.dias@exemplo.test', $link->email_destino);
        $this->assertEqualsWithDelta(now()->addHours(48)->timestamp, $link->expira_em->timestamp, 5);
        $this->assertNull($this->caio->fresh()->email_confirmado_em, 'só o link confirma');
    }

    public function test_conta_ja_confirmada_nao_pede_de_novo(): void
    {
        Sanctum::actingAs($this->dora, ['*']);

        $this->postJson('/api/conta/confirmacao')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este e-mail já está confirmado.');

        Mail::assertNothingSent();
        $this->assertSame(0, LinkDaConta::count());
    }

    public function test_o_link_confirma_e_nao_abre_sessao(): void
    {
        Sanctum::actingAs($this->caio, ['*']);
        $this->postJson('/api/conta/confirmacao')->assertOk();
        $token = $this->tokenDoEmail(ConfirmeSeuEmail::class, 'caio.dias@exemplo.test');
        $this->app['auth']->forgetGuards();

        $resposta = $this->comoSite()->postJson('/api/auth/confirmar-email', ['token' => $token]);

        $resposta->assertOk()->assertJsonPath('finalidade', 'confirmar_email')->assertJsonPath('email', 'caio.dias@exemplo.test');
        $resposta->assertJsonMissingPath('usuario');
        $this->assertNotNull($this->caio->fresh()->email_confirmado_em);
        $evento = EventoConta::where('tipo', 'email_confirmado')->sole();
        $this->assertSame($this->caio->id, $evento->usuario_id);
        $this->assertSame(['email' => 'caio.dias@exemplo.test'], $evento->dados);
        $this->assertGuest('web');
        $this->comoSite()->getJson('/api/auth/eu')->assertStatus(401);

        // Uso único.
        $this->comoSite()->postJson('/api/auth/confirmar-email', ['token' => $token])->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertSame(1, EventoConta::where('tipo', 'email_confirmado')->count());
    }

    public function test_link_ruim_vencido_ou_de_outra_finalidade_recebe_a_mesma_mensagem(): void
    {
        $links = app(LinkDaContaService::class);
        $senha = $links->emitir($this->caio, 'redefinir_senha', 'caio.dias@exemplo.test');
        $vencido = $links->emitir($this->caio, 'confirmar_email', 'caio.dias@exemplo.test');

        foreach (['', 'qualquer-coisa', $senha] as $token) {
            $this->postJson('/api/auth/confirmar-email', ['token' => $token])->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        }
        // O link de nova senha não foi gasto por engano.
        $this->assertNull(LinkDaConta::where('finalidade', 'redefinir_senha')->sole()->usado_em);

        $this->travelTo(now()->addHours(48)->addMinute());
        $this->postJson('/api/auth/confirmar-email', ['token' => $vencido])->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertNull($this->caio->fresh()->email_confirmado_em);
    }

    public function test_reenviar_sem_login_responde_sempre_igual_e_so_envia_se_ha_conta_nao_confirmada(): void
    {
        $respostas = [];
        foreach (['caio.dias@exemplo.test', 'ninguem@exemplo.test', 'dora.melo@exemplo.test'] as $email) {
            $resposta = $this->postJson('/api/auth/reenviar-confirmacao', ['email' => $email]);
            $resposta->assertStatus(202);
            $respostas[] = $resposta->getContent();
        }

        $this->assertCount(1, array_unique($respostas), 'o mesmo corpo para conta, sem conta e já confirmada');
        Mail::assertSent(ConfirmeSeuEmail::class, 1);
        Mail::assertSent(ConfirmeSeuEmail::class, fn (ConfirmeSeuEmail $mail) => $mail->hasTo('caio.dias@exemplo.test'));
        $this->assertSame(1, LinkDaConta::count());
    }

    public function test_reenviar_aceita_maiusculas_e_espacos(): void
    {
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => '  Caio.Dias@Exemplo.test '])->assertStatus(202);

        Mail::assertSent(ConfirmeSeuEmail::class, fn (ConfirmeSeuEmail $mail) => $mail->hasTo('caio.dias@exemplo.test'));
    }

    public function test_reenviar_invalida_o_link_anterior(): void
    {
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'caio.dias@exemplo.test'])->assertStatus(202);
        $primeiro = $this->tokenDoEmail(ConfirmeSeuEmail::class, 'caio.dias@exemplo.test');
        Mail::fake();
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'caio.dias@exemplo.test'])->assertStatus(202);
        $segundo = $this->tokenDoEmail(ConfirmeSeuEmail::class, 'caio.dias@exemplo.test');

        $this->postJson('/api/auth/confirmar-email', ['token' => $primeiro])->assertStatus(422);
        $this->postJson('/api/auth/confirmar-email', ['token' => $segundo])->assertOk();
    }

    public function test_reenviar_tem_limite_de_3_a_cada_15_minutos_por_email(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'caio.dias@exemplo.test'])->assertStatus(202);
        }

        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'CAIO.dias@exemplo.test'])->assertStatus(429);
        // Outro e-mail, mesmo endereço: não é atingido.
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'ninguem@exemplo.test'])->assertStatus(202);

        $this->travelTo(now()->addMinutes(16));
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'caio.dias@exemplo.test'])->assertStatus(202);
    }

    public function test_reenviar_sem_um_email_valido_recusa(): void
    {
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => ''])->assertStatus(422)->assertJsonPath('mensagem', 'Informe um e-mail válido.');
        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'sem-arroba'])->assertStatus(422)->assertJsonPath('mensagem', 'Informe um e-mail válido.');
        $this->postJson('/api/auth/reenviar-confirmacao')->assertStatus(422);
    }

    public function test_usar_o_link_tem_limite_de_20_por_minuto_por_endereco(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/auth/confirmar-email', ['token' => "ruim-{$i}"])->assertStatus(422);
        }

        $this->postJson('/api/auth/confirmar-email', ['token' => 'ruim-21'])->assertStatus(429);
    }
}
