<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\SenhaAlterada;
use App\Models\EventoConta;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\HistoricoDaConta;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Minha conta (DA6 do PLAN.md da etapa 3, item 2): ler, trocar o nome, trocar a senha. Os seis de fronteira do
 * playbook `minha-conta.md` estão aqui e nos outros arquivos da pasta (a troca de e-mail, na T10).
 */
class MinhaContaTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const ATUAL = 'senha-antiga-1';

    private const NOVA = 'Capim-Santo-47';

    private Usuario $ana;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', self::ATUAL);
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        Sanctum::actingAs($this->ana, ['*']);
    }

    private function trocarSenha(array $corpo = [], ?string $atual = self::ATUAL)
    {
        return $this->postJson('/api/conta/senha', $corpo + [
            'senha_atual' => $atual,
            'senha_nova' => self::NOVA,
            'senha_nova_confirmacao' => self::NOVA,
        ]);
    }

    public function test_as_sete_rotas_da_conta_pedem_login(): void
    {
        $this->app['auth']->forgetGuards();
        $rotas = [
            ['getJson', '/api/conta'],
            ['putJson', '/api/conta/nome'],
            ['postJson', '/api/conta/senha'],
            ['postJson', '/api/conta/email'],
            ['postJson', '/api/conta/email/cancelar'],
            ['postJson', '/api/conta/confirmacao'],
            ['postJson', '/api/conta/sair-dos-outros-aparelhos'],
        ];

        foreach ($rotas as [$metodo, $caminho]) {
            $this->{$metodo}($caminho)->assertStatus(401);
        }
    }

    public function test_le_a_propria_conta_sem_a_senha(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Esperança']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        $resposta = $this->getJson('/api/conta')->assertOk();

        $resposta->assertJsonPath('usuario.id', $this->ana->id)
            ->assertJsonPath('usuario.nome', 'Ana Ribeiro')
            ->assertJsonPath('usuario.email', 'ana.ribeiro@exemplo.test')
            ->assertJsonPath('usuario.email_confirmado', true)
            ->assertJsonPath('troca_de_email', null)
            ->assertJsonPath('fazendas.0.id', $fazenda->id)
            ->assertJsonPath('fazendas.0.nome', 'Fazenda Boa Esperança')
            ->assertJsonPath('fazendas.0.papel', 'dono')
            ->assertJsonPath('aparelhos', [])
            ->assertJsonPath('historico', [])
            ->assertJsonPath('termos', null);
        $this->assertStringNotContainsString('senha', strtolower((string) $resposta->getContent()), 'nem a coluna, nem o hash');
        $this->assertStringNotContainsString($this->bia->email, (string) $resposta->getContent());
    }

    public function test_email_nao_confirmado_aparece_como_falso(): void
    {
        $caio = $this->pessoa('Caio Dias', 'caio.dias@exemplo.test', 'senha-do-caio-3', confirmado: false);
        Sanctum::actingAs($caio, ['*']);

        $this->getJson('/api/conta')->assertOk()->assertJsonPath('usuario.email_confirmado', false);
    }

    public function test_o_papel_encerrado_e_a_fazenda_apagada_nao_aparecem(): void
    {
        $viva = Fazenda::create(['nome' => 'Fazenda Viva']);
        $deixada = Fazenda::create(['nome' => 'Fazenda Deixada']);
        $apagada = Fazenda::create(['nome' => 'Fazenda Apagada']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $viva->id, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $deixada->id, 'papel' => 'gerente'])
            ->forceFill(['ativo' => null, 'encerrado_em' => now()])->save();
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $apagada->id, 'papel' => 'dono']);
        $apagada->forceFill(['apagada_em' => now()])->save();

        $this->getJson('/api/conta')->assertOk()
            ->assertJsonCount(1, 'fazendas')
            ->assertJsonPath('fazendas.0.nome', 'Fazenda Viva');
    }

    public function test_so_as_fazendas_da_propria_conta_e_so_para_leitura(): void
    {
        $minha = Fazenda::create(['nome' => 'Fazenda do Vale']);
        $dela = Fazenda::create(['nome' => 'Fazenda da Bia']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $minha->id, 'papel' => 'gerente']);
        Papel::create(['usuario_id' => $this->bia->id, 'fazenda_id' => $dela->id, 'papel' => 'dono']);

        $this->getJson('/api/conta')->assertOk()->assertJsonCount(1, 'fazendas');

        // Ninguém muda o próprio papel por aqui: o corpo é ignorado.
        $this->putJson('/api/conta/nome', ['nome' => 'Ana Lima', 'papel' => 'dono', 'fazendas' => [['id' => $dela->id, 'papel' => 'dono']]])->assertOk();

        $this->assertSame('gerente', Papel::where('usuario_id', $this->ana->id)->sole()->papel);
        $this->assertSame(0, Papel::where('usuario_id', $this->ana->id)->where('fazenda_id', $dela->id)->count());
    }

    public function test_troca_o_nome_e_grava_antes_e_depois(): void
    {
        $this->putJson('/api/conta/nome', ['nome' => '  Ana Lima Ribeiro  '])
            ->assertOk()
            ->assertJsonPath('usuario.nome', 'Ana Lima Ribeiro');

        $this->assertSame('Ana Lima Ribeiro', $this->ana->fresh()->nome);
        $evento = EventoConta::where('usuario_id', $this->ana->id)->sole();
        $this->assertSame('nome_trocado', $evento->tipo);
        $this->assertSame(['antes' => 'Ana Ribeiro', 'depois' => 'Ana Lima Ribeiro'], $evento->dados);
        $this->assertSame($this->ana->id, $evento->autor_id);

        $this->getJson('/api/conta')->assertJsonPath('historico.0.texto', 'Nome trocado de Ana Ribeiro para Ana Lima Ribeiro');
    }

    public function test_nome_fora_de_2_a_80_letras_recusa(): void
    {
        foreach (['', 'A', ' B ', str_repeat('x', 81)] as $nome) {
            $this->putJson('/api/conta/nome', ['nome' => $nome])
                ->assertStatus(422)
                ->assertJsonPath('mensagem', 'Informe um nome de 2 a 80 letras.');
        }
        $this->assertSame('Ana Ribeiro', $this->ana->fresh()->nome);
        $this->assertSame(0, EventoConta::count());

        $this->putJson('/api/conta/nome', ['nome' => str_repeat('y', 80)])->assertOk();
    }

    public function test_senha_atual_errada_recusa_sem_mudar_nada(): void
    {
        $this->trocarSenha(atual: 'senha-errada-77')
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Senha atual incorreta.');

        $this->assertTrue(Hash::check(self::ATUAL, $this->ana->fresh()->senha));
        $this->assertSame(0, EventoConta::count());
        Mail::assertNothingSent();
    }

    public function test_troca_a_senha_grava_o_evento_e_avisa_por_email(): void
    {
        $this->trocarSenha()->assertOk();

        $ana = $this->ana->fresh();
        $this->assertTrue(Hash::check(self::NOVA, $ana->senha));
        $this->assertFalse(Hash::check(self::ATUAL, $ana->senha));

        $evento = EventoConta::where('usuario_id', $ana->id)->sole();
        $this->assertSame('senha_trocada', $evento->tipo);
        $this->assertNull($evento->dados);

        Mail::assertSent(SenhaAlterada::class, 1);
        Mail::assertSent(SenhaAlterada::class, fn (SenhaAlterada $mail) => $mail->hasTo('ana.ribeiro@exemplo.test')
            && $mail->hasSubject('A senha da sua conta Bovino foi trocada'));
        $this->getJson('/api/conta')->assertJsonPath('historico.0.texto', 'Senha trocada');
    }

    public function test_o_email_de_senha_alterada_diz_o_que_a_da11_manda(): void
    {
        $this->travelTo(now()->setTimezone('UTC')->setDate(2026, 12, 2)->setTime(17, 5));

        $this->trocarSenha()->assertOk();

        Mail::assertSent(SenhaAlterada::class, function (SenhaAlterada $mail) {
            $mail->assertSeeInText('Olá, Ana.');
            $mail->assertSeeInText('A senha da sua conta foi trocada em 02/12/2026, às 14:05.');
            $mail->assertSeeInText('Os outros aparelhos saíram da conta.');
            $mail->assertSeeInText('Esqueci minha senha');
            $mail->assertDontSeeInText('equipe Bovino');
            $mail->assertSeeInHtml('Esqueci minha senha');

            return true;
        });
    }

    public function test_nenhum_evento_guarda_a_senha_nem_link(): void
    {
        $this->trocarSenha()->assertOk();
        $this->putJson('/api/conta/nome', ['nome' => 'Ana Souza'])->assertOk();
        $this->postJson('/api/conta/sair-dos-outros-aparelhos')->assertOk();

        $this->assertGreaterThanOrEqual(3, EventoConta::count());
        foreach (EventoConta::all() as $evento) {
            $texto = json_encode($evento->getAttributes());
            $this->assertStringNotContainsString(self::ATUAL, $texto);
            $this->assertStringNotContainsString(self::NOVA, $texto);
            $this->assertStringNotContainsString('#t=', $texto);
            $this->assertStringNotContainsString('token', strtolower($texto));
        }
    }

    public function test_senha_nova_fraca_ou_com_confirmacao_errada_recusa_e_nada_muda(): void
    {
        $this->trocarSenha(['senha_nova' => 'curta7!', 'senha_nova_confirmacao' => 'curta7!'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'A senha precisa ter pelo menos 8 caracteres.');

        $this->trocarSenha(['senha_nova_confirmacao' => 'Capim-Santo-48'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'A confirmação não confere.');

        $this->assertTrue(Hash::check(self::ATUAL, $this->ana->fresh()->senha));
        $this->assertSame(0, EventoConta::count());
        Mail::assertNothingSent();
    }

    public function test_senha_vazada_recusa(): void
    {
        config(['bovino.senha.conferir_vazamento' => true]);
        $hash = strtoupper(sha1('Girassol-Raro-93'));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr($hash, 5).":4321\r\nAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA:2", 200)]);

        $this->trocarSenha(['senha_nova' => 'Girassol-Raro-93', 'senha_nova_confirmacao' => 'Girassol-Raro-93'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Essa senha é muito comum e fácil de adivinhar. Crie uma senha mais forte.');

        $this->assertTrue(Hash::check(self::ATUAL, $this->ana->fresh()->senha));
    }

    public function test_trocar_a_senha_apaga_as_chaves_antigas_so_da_propria_conta(): void
    {
        $this->ana->createToken('celular');
        $this->ana->createToken('notebook');
        $this->bia->createToken('da-bia');
        $this->assertSame(2, $this->ana->tokens()->count());

        $this->trocarSenha()->assertOk();

        $this->assertSame(0, $this->ana->tokens()->count());
        $this->assertSame(1, $this->bia->tokens()->count());
    }

    public function test_sair_dos_outros_aparelhos_conta_e_grava(): void
    {
        $this->ana->createToken('celular');
        $this->ana->createToken('tablet');
        $this->ana->createToken('notebook');
        $this->bia->createToken('da-bia');

        $this->postJson('/api/conta/sair-dos-outros-aparelhos')
            ->assertOk()
            ->assertJsonPath('sessoes_encerradas', 3);

        $this->assertSame(0, $this->ana->tokens()->count());
        $this->assertSame(1, $this->bia->tokens()->count());
        $evento = EventoConta::where('usuario_id', $this->ana->id)->sole();
        $this->assertSame('sessoes_encerradas', $evento->tipo);
        $this->assertSame(['quantos' => 3], $evento->dados);
        $this->getJson('/api/conta')->assertJsonPath('historico.0.texto', 'Saiu dos outros aparelhos (3)');
    }

    public function test_um_usuario_id_no_corpo_e_ignorado_em_todas_as_acoes(): void
    {
        $this->putJson('/api/conta/nome', ['nome' => 'Ana Nova', 'usuario_id' => $this->bia->id])->assertOk();
        $this->trocarSenha(['usuario_id' => $this->bia->id, 'id' => $this->bia->id])->assertOk();
        $this->postJson('/api/conta/sair-dos-outros-aparelhos', ['usuario_id' => $this->bia->id])->assertOk();

        $bia = $this->bia->fresh();
        $this->assertSame('Bia Campos', $bia->nome);
        $this->assertTrue(Hash::check('senha-da-bia-9', $bia->senha));
        $this->assertSame(0, EventoConta::where('usuario_id', $bia->id)->count());
        $this->assertSame('Ana Nova', $this->ana->fresh()->nome);
        $this->assertSame(3, EventoConta::where('usuario_id', $this->ana->id)->count());
    }

    public function test_a_senha_atual_errada_conta_no_limite_de_5_a_cada_15_minutos(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->trocarSenha(atual: "errada-numero-{$i}")->assertStatus(422)->assertJsonPath('mensagem', 'Senha atual incorreta.');
        }

        // A sexta recusa sem conferir, nem com a senha certa.
        $this->trocarSenha(atual: self::ATUAL)->assertStatus(429);
        $this->assertTrue(Hash::check(self::ATUAL, $this->ana->fresh()->senha));

        // Outra conta não é atingida.
        Sanctum::actingAs($this->bia, ['*']);
        $this->trocarSenha(atual: 'senha-da-bia-9')->assertOk();

        // Passados os 15 minutos, volta.
        Sanctum::actingAs($this->ana, ['*']);
        $this->travelTo(now()->addMinutes(16));
        $this->trocarSenha(atual: self::ATUAL)->assertOk();
    }

    public function test_senha_atual_certa_devolve_a_reserva_do_limite(): void
    {
        // Este teste é do limite da senha atual: o da troca de e-mail (5 por hora, LimiteDaTrocaDeEmailTest) sai do caminho.
        RateLimiter::for('trocar-email', fn () => Limit::none());

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/conta/email', ['email_novo' => 'ana.nova@exemplo.test', 'senha_atual' => "errada-numero-{$i}"])->assertStatus(422);
        }
        // A certa não gasta uma tentativa: sobram 1 erro permitido.
        $this->postJson('/api/conta/email', ['email_novo' => 'ana.nova@exemplo.test', 'senha_atual' => self::ATUAL])->assertOk();

        $this->postJson('/api/conta/email', ['email_novo' => 'ana.nova@exemplo.test', 'senha_atual' => 'errada-numero-5'])->assertStatus(422);
        $this->postJson('/api/conta/email', ['email_novo' => 'ana.nova@exemplo.test', 'senha_atual' => 'errada-numero-6'])->assertStatus(429);
    }

    public function test_o_historico_traz_so_as_10_entradas_mais_novas(): void
    {
        $historico = app(HistoricoDaConta::class);
        for ($i = 1; $i <= 12; $i++) {
            $historico->registrar($this->ana, $this->ana, 'nome_trocado', ['antes' => "Nome {$i}", 'depois' => 'Nome '.($i + 1)]);
        }
        $historico->registrar($this->bia, $this->bia, 'senha_trocada');
        $historico->registrar($this->ana, null, 'senha_redefinida_pela_agencia');

        $resposta = $this->getJson('/api/conta')->assertOk();

        $resposta->assertJsonCount(10, 'historico');
        $resposta->assertJsonPath('historico.0.texto', 'Senha redefinida pela equipe Bovino');
        $resposta->assertJsonPath('historico.0.pela_agencia', true);
        $resposta->assertJsonPath('historico.1.texto', 'Nome trocado de Nome 12 para Nome 13');
        $resposta->assertJsonPath('historico.1.pela_agencia', false);
        $resposta->assertJsonPath('historico.9.texto', 'Nome trocado de Nome 4 para Nome 5');
        $this->assertNotEmpty($resposta->json('historico.0.quando'));
    }

    public function test_o_historico_escreve_os_textos_da_da3(): void
    {
        $historico = app(HistoricoDaConta::class);
        $historico->registrar($this->ana, $this->ana, 'troca_de_email_pedida', ['email' => 'nova@exemplo.test']);
        $historico->registrar($this->ana, $this->ana, 'email_trocado', ['antes' => 'a@exemplo.test', 'depois' => 'b@exemplo.test']);
        $historico->registrar($this->ana, $this->ana, 'email_confirmado', ['email' => 'a@exemplo.test']);
        $historico->registrar($this->ana, $this->ana, 'senha_redefinida');
        $historico->registrar($this->ana, $this->ana, 'troca_de_email_cancelada', ['email' => 'nova@exemplo.test']);

        $textos = collect($this->getJson('/api/conta')->json('historico'))->pluck('texto')->all();

        $this->assertSame([
            'Troca de e-mail cancelada',
            'Senha nova criada pelo "Esqueci minha senha"',
            'E-mail confirmado',
            'E-mail trocado de a@exemplo.test para b@exemplo.test',
            'Troca de e-mail pedida para nova@exemplo.test',
        ], $textos);
    }

    public function test_outra_pessoa_nao_aparece_na_conta_lida(): void
    {
        app(HistoricoDaConta::class)->registrar($this->bia, $this->bia, 'nome_trocado', ['antes' => 'Bia', 'depois' => 'Beatriz']);
        DB::table('sessions')->insert(['id' => 'sessao-da-bia', 'user_id' => $this->bia->id, 'ip_address' => '10.0.0.9', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);

        $this->getJson('/api/conta')->assertOk()->assertJsonPath('historico', [])->assertJsonPath('aparelhos', []);
    }
}
