<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\JaTemConta;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/** E5-A3.11 (CC1, DQ23): a escolha do Criar conta vai no link de confirmação e não se grava na conta. */
class CaminhoDoCadastroTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SENHA = 'Capim-Santo-47';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br'], 'app.frontend_url' => self::SITE]);
    }

    private function registrar(string $email, array $extra = [], string $ip = '203.0.113.10'): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/registrar', $extra + [
            'nome' => 'Ana Ribeiro', 'genero' => 'feminino', 'email' => $email, 'senha' => self::SENHA,
            'senha_confirmacao' => self::SENHA, 'termos_versao' => (string) config('bovino.termos.versao'),
        ])->assertStatus(202)->assertExactJson(['mensagem' => "Enviamos um link para {$email}. Abra o e-mail para confirmar a conta."]);
    }

    private function linkDe(string $email): string
    {
        return (string) Mail::sent(ConfirmeSeuEmail::class, fn (ConfirmeSeuEmail $m) => $m->hasTo($email))->last()->link;
    }

    private function assertLinkComAEscolha(string $email): void
    {
        $this->assertStringStartsWith(self::SITE.'/confirmar-email?caminho=motorista#t=', $this->linkDe($email));
    }

    private function assertLinkDeSempre(string $email): void
    {
        $this->assertStringStartsWith(self::SITE.'/confirmar-email#t=', $this->linkDe($email));
    }

    public function test_so_o_motorista_muda_o_link_e_o_valor_de_fora_e_ignorado(): void
    {
        $casos = [
            'ana@exemplo.test' => ['caminho' => 'motorista'],
            'bruno@exemplo.test' => [],
            'carla@exemplo.test' => ['caminho' => 'fazenda'],
            'davi@exemplo.test' => ['caminho' => 'admin'],
            'elisa@exemplo.test' => ['caminho' => '../painel'],
            'fabio@exemplo.test' => ['caminho' => ['motorista']],
        ];
        $ip = 20;
        foreach ($casos as $email => $extra) {
            $this->registrar($email, $extra, '203.0.113.'.$ip++);
        }

        $this->assertLinkComAEscolha('ana@exemplo.test');
        foreach (['bruno', 'carla', 'davi', 'elisa', 'fabio'] as $nome) {
            $this->assertLinkDeSempre("{$nome}@exemplo.test");
        }
    }

    public function test_quem_ja_tem_conta_recebe_o_aviso_sem_link_com_e_sem_a_escolha(): void
    {
        $this->pessoa('Ana Ribeiro', 'ana@exemplo.test');

        $this->registrar('ana@exemplo.test', ['caminho' => 'motorista'], '203.0.113.31');
        $this->registrar('ana@exemplo.test', [], '203.0.113.32');

        Mail::assertSent(JaTemConta::class, 2);
        Mail::assertNotSent(ConfirmeSeuEmail::class);
    }

    public function test_o_reenvio_sem_login_leva_a_escolha_e_responde_igual_com_e_sem_conta(): void
    {
        $this->pessoa('Ana Ribeiro', 'ana@exemplo.test', confirmado: false);
        $resposta = ['mensagem' => 'Se este e-mail tiver uma conta ainda não confirmada, enviamos um novo link. Ele vale por 48 horas.'];

        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'ana@exemplo.test', 'caminho' => 'motorista'])
            ->assertStatus(202)->assertExactJson($resposta);
        $this->assertLinkComAEscolha('ana@exemplo.test');

        $this->postJson('/api/auth/reenviar-confirmacao', ['email' => 'ninguem@exemplo.test', 'caminho' => 'motorista'])
            ->assertStatus(202)->assertExactJson($resposta);
        Mail::assertSent(ConfirmeSeuEmail::class, 1);
    }

    public function test_o_reenviar_da_minha_conta_continua_sem_a_escolha(): void
    {
        Sanctum::actingAs($this->pessoa('Ana Ribeiro', 'ana@exemplo.test', confirmado: false), ['*']);

        $this->postJson('/api/conta/confirmacao', ['caminho' => 'motorista'])->assertOk()->assertJsonPath('email_enviado', true);

        $this->assertLinkDeSempre('ana@exemplo.test');
    }

    public function test_a_conta_e_igual_com_e_sem_a_escolha_e_o_link_com_ela_confirma(): void
    {
        $this->registrar('ana@exemplo.test', ['caminho' => 'motorista'], '203.0.113.41');
        $this->registrar('bruno@exemplo.test', [], '203.0.113.42');

        $linha = fn (string $email) => collect(Usuario::where('email', $email)->sole()->getAttributes())
            ->except(['id', 'email', 'senha', 'created_at', 'updated_at'])->all();
        $this->assertSame($linha('bruno@exemplo.test'), $linha('ana@exemplo.test'));

        $token = $this->tokenDoEmail(ConfirmeSeuEmail::class, 'ana@exemplo.test');
        $this->postJson('/api/auth/confirmar-email', ['token' => $token])->assertOk()
            ->assertExactJson(['finalidade' => 'confirmar_email', 'email' => 'ana@exemplo.test']);
        $this->assertNotNull(Usuario::where('email', 'ana@exemplo.test')->sole()->email_confirmado_em);
    }
}
