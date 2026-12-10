<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\NovaSenha;
use App\Mail\SenhaAlterada;
use App\Models\EventoConta;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use App\Services\TravaDeEntrada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * "Esqueci minha senha" (DA7): a mesma resposta com ou sem conta, o link de 1 hora e de uso único, a senha nova
 * que derruba tudo e não abre sessão.
 */
class EsqueciSenhaTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const MENSAGEM_LINK = 'Este link não vale mais. Peça um novo.';

    private const NOVA = 'Capim-Santo-47';

    private Usuario $ana;

    private Usuario $caio;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $this->caio = $this->pessoa('Caio Dias', 'caio.dias@exemplo.test', 'senha-do-caio-3', confirmado: false);
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
    }

    private function esqueci(string $email)
    {
        return $this->postJson('/api/auth/esqueci-senha', ['email' => $email]);
    }

    private function redefinir(string $token, string $nova = self::NOVA, ?string $confirmacao = null)
    {
        return $this->comoSite()->postJson('/api/auth/redefinir-senha', [
            'token' => $token, 'senha_nova' => $nova, 'senha_nova_confirmacao' => $confirmacao ?? $nova,
        ]);
    }

    private function pedirLink(Usuario $quem): string
    {
        Mail::fake();
        $this->esqueci($quem->email)->assertStatus(202);

        return $this->tokenDoEmail(NovaSenha::class, $quem->email);
    }

    public function test_a_mesma_resposta_para_email_com_conta_sem_conta_e_nao_confirmado(): void
    {
        $respostas = [];
        foreach (['ana.ribeiro@exemplo.test', 'ninguem@exemplo.test', 'caio.dias@exemplo.test'] as $email) {
            $resposta = $this->esqueci($email);
            $resposta->assertStatus(202)->assertJsonPath('mensagem', 'Se este e-mail tiver conta, enviamos um link para criar uma senha nova. Ele vale por 1 hora.');
            $respostas[] = $resposta->getContent();
        }

        $this->assertCount(1, array_unique($respostas));
    }

    public function test_o_link_so_sai_quando_ha_conta(): void
    {
        foreach (['ana.ribeiro@exemplo.test', 'ninguem@exemplo.test', 'caio.dias@exemplo.test'] as $email) {
            $this->esqueci($email)->assertStatus(202);
        }

        Mail::assertSent(NovaSenha::class, 2);
        Mail::assertSent(NovaSenha::class, fn (NovaSenha $mail) => $mail->hasTo('ana.ribeiro@exemplo.test'));
        Mail::assertSent(NovaSenha::class, fn (NovaSenha $mail) => $mail->hasTo('caio.dias@exemplo.test'));
        Mail::assertNotSent(NovaSenha::class, fn (NovaSenha $mail) => $mail->hasTo('ninguem@exemplo.test'));
        $this->assertSame(2, LinkDaConta::where('finalidade', 'redefinir_senha')->count());
    }

    public function test_o_email_de_nova_senha_diz_o_que_a_da11_manda(): void
    {
        $this->esqueci('  Ana.Ribeiro@Exemplo.test ')->assertStatus(202);

        Mail::assertSent(NovaSenha::class, function (NovaSenha $mail) {
            $mail->assertSeeInText('Olá, Ana.');
            $mail->assertSeeInText('O link vale por 1 hora e serve uma vez só.');
            $mail->assertSeeInText('a sua senha continua a mesma');
            $mail->assertSeeInText('Criar senha nova');
            $this->assertStringContainsString('/nova-senha#t=', $mail->link);

            return $mail->hasTo('ana.ribeiro@exemplo.test') && $mail->hasSubject('Crie uma senha nova no Bovino');
        });
    }

    public function test_o_link_vale_1_hora_e_so_uma_vez(): void
    {
        $token = $this->pedirLink($this->ana);
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, LinkDaConta::sole()->expira_em->timestamp, 5);

        $this->travelTo(now()->addMinutes(59));
        $this->redefinir($token)->assertOk();
        $this->redefinir($token, 'Outra-Senha-58')->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertTrue(Hash::check(self::NOVA, $this->ana->fresh()->senha));
    }

    public function test_depois_de_1_hora_o_link_nao_vale(): void
    {
        $token = $this->pedirLink($this->ana);

        $this->travelTo(now()->addMinutes(61));

        $this->redefinir($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->assertTrue(Hash::check('senha-antiga-1', $this->ana->fresh()->senha));
    }

    public function test_um_pedido_novo_invalida_o_anterior(): void
    {
        $primeiro = $this->pedirLink($this->ana);
        $segundo = $this->pedirLink($this->ana);

        $this->assertNotSame($primeiro, $segundo);
        $this->redefinir($primeiro)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        $this->redefinir($segundo)->assertOk();
    }

    public function test_senha_fraca_ou_confirmacao_errada_recusa_sem_gastar_o_link(): void
    {
        $token = $this->pedirLink($this->ana);

        $this->redefinir($token, 'curta7!')->assertStatus(422)->assertJsonPath('mensagem', 'A senha precisa ter pelo menos 8 caracteres.');
        $this->redefinir($token, self::NOVA, 'Capim-Santo-48')->assertStatus(422)->assertJsonPath('mensagem', 'A confirmação não confere.');

        config(['bovino.senha.conferir_vazamento' => true]);
        $hash = strtoupper(sha1('Girassol-Raro-93'));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr($hash, 5).":4321\r\nAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA:2", 200)]);
        $this->redefinir($token, 'Girassol-Raro-93')->assertStatus(422)->assertJsonPath('mensagem', 'Essa senha é muito comum e fácil de adivinhar. Crie uma senha mais forte.');

        $this->assertNull(LinkDaConta::sole()->usado_em, 'a recusa não gasta o link');
        $this->assertTrue(Hash::check('senha-antiga-1', $this->ana->fresh()->senha));
        config(['bovino.senha.conferir_vazamento' => false]);
        $this->redefinir($token)->assertOk();
    }

    public function test_a_senha_nova_derruba_tudo_confirma_o_email_zera_a_trava_e_avisa(): void
    {
        $this->ana->createToken('celular');
        $this->ana->createToken('notebook');
        $this->bia->createToken('da-bia');
        foreach (['sessao-ana-1', 'sessao-ana-2', 'sessao-bia-1'] as $i => $id) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => str_contains($id, 'ana') ? $this->ana->id : $this->bia->id,
                'ip_address' => '10.0.0.'.($i + 1), 'user_agent' => 'x', 'payload' => '', 'last_activity' => time(),
            ]);
        }
        // A trava de entrada do e-mail está cheia.
        $trava = app(TravaDeEntrada::class);
        for ($i = 0; $i < 10; $i++) {
            $trava->reservar('caio.dias@exemplo.test');
        }
        $this->assertNull($this->caio->email_confirmado_em);
        $token = $this->pedirLink($this->caio);
        $tokenAna = $this->pedirLink($this->ana);

        $this->redefinir($tokenAna)->assertOk()->assertJsonPath('mensagem', 'Senha trocada. Entre com a nova senha.');

        $this->assertSame(0, $this->ana->tokens()->count());
        $this->assertSame(1, $this->bia->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->ana->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->bia->id)->count());

        $this->redefinir($token, 'Pasto-Verde-902')->assertOk();
        $caio = $this->caio->fresh();
        $this->assertNotNull($caio->email_confirmado_em, 'quem recebeu o link provou que o e-mail é seu');
        $this->assertTrue(Hash::check('Pasto-Verde-902', $caio->senha));
        // A trava foi zerada: entra com a senha nova.
        $this->entrarPeloSite('caio.dias@exemplo.test', 'Pasto-Verde-902');
        $this->comoSite()->postJson('/api/auth/login', ['identificador' => 'caio.dias@exemplo.test', 'senha' => 'senha-do-caio-3'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Credenciais inválidas.');

        $evento = EventoConta::where('usuario_id', $caio->id)->where('tipo', 'senha_redefinida')->sole();
        $this->assertNull($evento->dados);
        $this->assertSame($caio->id, $evento->autor_id);
        $this->assertSame(1, EventoConta::where('usuario_id', $this->ana->id)->where('tipo', 'senha_redefinida')->count());
        Mail::assertSent(SenhaAlterada::class, fn (SenhaAlterada $mail) => $mail->hasTo('caio.dias@exemplo.test'));
        foreach (EventoConta::all() as $e) {
            $this->assertStringNotContainsString(self::NOVA, json_encode($e->getAttributes()));
            $this->assertStringNotContainsString('Pasto-Verde-902', json_encode($e->getAttributes()));
        }
    }

    public function test_o_aviso_de_senha_alterada_sai_para_a_conta(): void
    {
        $token = $this->pedirLink($this->ana);

        $this->redefinir($token)->assertOk();

        Mail::assertSent(SenhaAlterada::class, 1);
        Mail::assertSent(SenhaAlterada::class, function (SenhaAlterada $mail) {
            $mail->assertDontSeeInText('equipe Bovino');

            return $mail->hasTo('ana.ribeiro@exemplo.test');
        });
    }

    public function test_redefinir_nao_abre_sessao_e_a_senha_antiga_deixa_de_valer(): void
    {
        $token = $this->pedirLink($this->ana);

        $resposta = $this->redefinir($token)->assertOk();

        $resposta->assertJsonMissingPath('usuario');
        $resposta->assertJsonMissingPath('token');
        $this->assertGuest('web');
        $this->comoSite()->getJson('/api/auth/eu')->assertStatus(401);
        $this->comoSite()->postJson('/api/auth/login', ['identificador' => 'ana.ribeiro@exemplo.test', 'senha' => 'senha-antiga-1'])->assertStatus(422);
        $this->comoSite()->postJson('/api/auth/login', ['identificador' => 'ana.ribeiro@exemplo.test', 'senha' => self::NOVA])->assertOk();
    }

    public function test_link_ruim_ou_de_outra_finalidade_recebe_a_mesma_mensagem(): void
    {
        $this->postJson('/api/conta/confirmacao');
        $this->comoSite()->postJson('/api/auth/reenviar-confirmacao', ['email' => 'caio.dias@exemplo.test'])->assertStatus(202);
        $deConfirmar = $this->tokenDoEmail(ConfirmeSeuEmail::class, 'caio.dias@exemplo.test');

        foreach (['', 'qualquer-coisa', $deConfirmar] as $token) {
            $this->redefinir($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_LINK);
        }
        $this->assertNull(LinkDaConta::where('finalidade', 'confirmar_email')->sole()->usado_em);
    }

    public function test_esqueci_tem_limite_de_3_a_cada_15_minutos_por_email(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->esqueci('ana.ribeiro@exemplo.test')->assertStatus(202);
        }

        $this->esqueci('ANA.ribeiro@exemplo.test')->assertStatus(429)->assertJsonStructure(['mensagem']);
        $this->esqueci('bia.campos@exemplo.test')->assertStatus(202);

        $this->travelTo(now()->addMinutes(16));
        $this->esqueci('ana.ribeiro@exemplo.test')->assertStatus(202);
    }

    public function test_esqueci_tem_limite_de_10_por_hora_por_endereco(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->esqueci("pessoa{$i}@exemplo.test")->assertStatus(202);
        }

        $this->esqueci('pessoa11@exemplo.test')->assertStatus(429);
        $this->travelTo(now()->addMinutes(61));
        $this->esqueci('pessoa11@exemplo.test')->assertStatus(202);
    }

    public function test_esqueci_sem_um_email_valido_recusa(): void
    {
        $this->esqueci('')->assertStatus(422)->assertJsonPath('mensagem', 'Informe um e-mail válido.');
        $this->esqueci('sem-arroba')->assertStatus(422)->assertJsonPath('mensagem', 'Informe um e-mail válido.');
    }

    public function test_usar_o_link_de_nova_senha_tem_limite_de_20_por_minuto_por_endereco(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/auth/redefinir-senha', ['token' => "ruim-{$i}", 'senha_nova' => self::NOVA, 'senha_nova_confirmacao' => self::NOVA])->assertStatus(422);
        }

        $this->postJson('/api/auth/redefinir-senha', ['token' => 'ruim-21', 'senha_nova' => self::NOVA, 'senha_nova_confirmacao' => self::NOVA])->assertStatus(429);
    }
}
