<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\JaTemConta;
use App\Models\AceiteTermos;
use App\Models\EventoConta;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Cadastro (DA9, item 3): POST /api/auth/registrar. A mesma resposta com ou sem conta (P1), o aceite dos termos,
 * o link de confirmação, nenhuma sessão aberta e os dois limites (5 por hora por endereço, 3 por hora por e-mail).
 */
class CadastroTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SENHA = 'Capim-Santo-47';

    private string $versao;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->versao = (string) config('bovino.termos.versao');
    }

    private function cadastrar(array $troca = [], bool $comoSite = false)
    {
        $corpo = array_merge([
            'nome' => 'Dora Nogueira',
            'genero' => 'feminino',
            'email' => 'dora.nogueira@exemplo.test',
            'senha' => self::SENHA,
            'senha_confirmacao' => self::SENHA,
            'termos_versao' => $this->versao,
        ], $troca);

        return ($comoSite ? $this->comoSite() : $this)->postJson('/api/auth/registrar', $corpo);
    }

    private function mensagemDe(string $email): string
    {
        return "Enviamos um link para {$email}. Abra o e-mail para confirmar a conta.";
    }

    public function test_e_mail_novo_responde_202_e_cria_a_conta_sem_confirmacao(): void
    {
        $this->cadastrar()->assertStatus(202)->assertExactJson(['mensagem' => $this->mensagemDe('dora.nogueira@exemplo.test')]);

        $dora = Usuario::where('email', 'dora.nogueira@exemplo.test')->sole();
        $this->assertSame('Dora Nogueira', $dora->nome);
        $this->assertNull($dora->email_confirmado_em);
        $this->assertFalse((bool) $dora->eh_administrador);
        $this->assertNotSame(self::SENHA, $dora->senha);
        $this->assertTrue(password_verify(self::SENHA, $dora->senha));
    }

    public function test_e_mail_novo_grava_o_aceite_os_dois_eventos_e_o_link(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeader('User-Agent', 'Navegador-da-Elisa/1.0')
            ->postJson('/api/auth/registrar', [
                'nome' => 'Elisa Prado', 'genero' => 'feminino', 'email' => 'elisa.prado@exemplo.test', 'senha' => self::SENHA,
                'senha_confirmacao' => self::SENHA, 'termos_versao' => $this->versao,
            ])->assertStatus(202);

        $elisa = Usuario::where('email', 'elisa.prado@exemplo.test')->sole();

        $aceite = AceiteTermos::where('usuario_id', $elisa->id)->sole();
        $this->assertSame($this->versao, $aceite->versao);
        $this->assertSame(64, strlen($aceite->hash_termos));
        $this->assertSame(64, strlen($aceite->hash_privacidade));
        $this->assertSame('203.0.113.9', $aceite->ip, 'o aceite, gravado depois da resposta, guarda o endereço do pedido');
        $this->assertSame('Navegador-da-Elisa/1.0', $aceite->user_agent);

        $tipos = EventoConta::where('usuario_id', $elisa->id)->orderBy('id')->pluck('tipo')->all();
        $this->assertSame(['conta_criada', 'termos_aceitos'], $tipos);

        $link = LinkDaConta::where('usuario_id', $elisa->id)->sole();
        $this->assertSame('confirmar_email', $link->finalidade);
        $this->assertSame('elisa.prado@exemplo.test', $link->email_destino);
        $this->assertNull($link->usado_em);

        Mail::assertSent(ConfirmeSeuEmail::class, 1);
        $this->assertNotSame('', $this->tokenDoEmail(ConfirmeSeuEmail::class, 'elisa.prado@exemplo.test'));
        Mail::assertNotSent(JaTemConta::class);
    }

    public function test_a_resposta_e_igual_para_e_mail_novo_com_conta_confirmada_e_nao_confirmada(): void
    {
        $this->pessoa('Fabio Lins', 'fabio.lins@exemplo.test', 'senha-do-fabio-2');
        $this->pessoa('Gina Alves', 'gina.alves@exemplo.test', 'senha-da-gina-6', confirmado: false);

        $respostas = [];
        foreach (['novo.cadastro@exemplo.test', 'fabio.lins@exemplo.test', 'gina.alves@exemplo.test'] as $email) {
            $resposta = $this->cadastrar(['email' => $email]);
            $resposta->assertStatus(202)->assertExactJson(['mensagem' => $this->mensagemDe($email)]);
            // O corpo muda só no endereço: trocado pelo marcador, as três respostas são a mesma.
            $respostas[] = str_replace($email, '<email>', $resposta->getContent());
        }

        $this->assertCount(1, array_unique($respostas));
    }

    public function test_e_mail_com_conta_nao_cria_nada_e_manda_ja_tem_conta(): void
    {
        $this->pessoa('Hugo Maia', 'hugo.maia@exemplo.test', 'senha-do-hugo-5');
        $this->pessoa('Iara Rocha', 'iara.rocha@exemplo.test', 'senha-da-iara-8', confirmado: false);
        $antes = [
            'usuarios' => DB::table('usuarios')->count(),
            'aceites' => DB::table('aceites_termos')->count(),
            'links' => DB::table('links_da_conta')->count(),
            'eventos' => DB::table('eventos_conta')->count(),
        ];

        $this->cadastrar(['nome' => 'Outro Nome', 'email' => 'hugo.maia@exemplo.test'])->assertStatus(202);
        $this->cadastrar(['nome' => 'Outro Nome', 'email' => 'iara.rocha@exemplo.test'])->assertStatus(202);

        $this->assertSame($antes, [
            'usuarios' => DB::table('usuarios')->count(),
            'aceites' => DB::table('aceites_termos')->count(),
            'links' => DB::table('links_da_conta')->count(),
            'eventos' => DB::table('eventos_conta')->count(),
        ]);
        // A conta que já existia não muda (nem a senha, nem o nome).
        $hugo = Usuario::where('email', 'hugo.maia@exemplo.test')->sole();
        $this->assertSame('Hugo Maia', $hugo->nome);
        $this->assertTrue(password_verify('senha-do-hugo-5', $hugo->senha));

        Mail::assertSent(JaTemConta::class, 2);
        Mail::assertSent(JaTemConta::class, fn (JaTemConta $m) => $m->hasTo('hugo.maia@exemplo.test'));
        Mail::assertSent(JaTemConta::class, fn (JaTemConta $m) => $m->hasTo('iara.rocha@exemplo.test'));
        Mail::assertNotSent(ConfirmeSeuEmail::class);
    }

    public function test_sem_genero_ou_com_outro_valor_recusa_no_campo_e_nada_nasce(): void
    {
        $semGenero = [
            'nome' => 'Raul Pinto', 'email' => 'raul.pinto@exemplo.test', 'senha' => self::SENHA,
            'senha_confirmacao' => self::SENHA, 'termos_versao' => $this->versao,
        ];

        $this->postJson('/api/auth/registrar', $semGenero)->assertStatus(422)
            ->assertJsonValidationErrors('genero')->assertJsonPath('errors.genero.0', 'Escolha o gênero.');

        foreach (['outro', '', 'Masculino', 'FEMININO'] as $valor) {
            cache()->flush();
            $this->cadastrar(['email' => 'raul.pinto@exemplo.test', 'genero' => $valor])->assertStatus(422)
                ->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        }

        $this->assertSame(0, Usuario::count());
        $this->assertSame(0, AceiteTermos::count());
        Mail::assertNothingOutgoing();
    }

    public function test_o_genero_e_validado_antes_de_olhar_se_o_e_mail_tem_conta(): void
    {
        $this->pessoa('Sandra Melo', 'sandra.melo@exemplo.test', 'senha-da-sandra-4');

        $this->cadastrar(['email' => 'sandra.melo@exemplo.test', 'genero' => 'outro'])->assertStatus(422)
            ->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        Mail::assertNothingOutgoing();
    }

    public function test_masculino_e_feminino_criam_a_conta_com_o_valor(): void
    {
        $this->cadastrar(['email' => 'tadeu.cunha@exemplo.test', 'genero' => 'masculino'])->assertStatus(202);
        $this->cadastrar(['email' => 'ursula.gomes@exemplo.test', 'genero' => 'feminino'])->assertStatus(202);

        $this->assertSame('masculino', Usuario::where('email', 'tadeu.cunha@exemplo.test')->sole()->genero);
        $this->assertSame('feminino', Usuario::where('email', 'ursula.gomes@exemplo.test')->sole()->genero);
    }

    public function test_e_mail_que_ja_tem_conta_ignora_o_genero_mandado_e_responde_igual(): void
    {
        $vera = $this->pessoa('Vera Lopes', 'vera.lopes@exemplo.test', 'senha-da-vera-2');
        $vera->forceFill(['genero' => 'feminino'])->save();
        $wilson = $this->pessoa('Wilson Reis', 'wilson.reis@exemplo.test', 'senha-do-wilson-7', confirmado: false);
        $xavier = $this->pessoa('Xavier Dantas', 'xavier.dantas@exemplo.test', 'senha-do-xavier-3');

        $respostas = [str_replace('novo.genero@exemplo.test', '<email>', $this->cadastrar(['email' => 'novo.genero@exemplo.test', 'genero' => 'masculino'])->assertStatus(202)->getContent())];
        foreach ([[$vera, 'masculino', 'feminino'], [$wilson, 'feminino', null], [$xavier, 'masculino', null]] as [$conta, $mandado, $antes]) {
            $resposta = $this->cadastrar(['email' => $conta->email, 'genero' => $mandado])->assertStatus(202);
            $respostas[] = str_replace($conta->email, '<email>', $resposta->getContent());
            $this->assertSame($antes, $conta->fresh()->genero, "{$conta->email}: o gênero da conta não muda");
        }

        $this->assertCount(1, array_unique($respostas));
        Mail::assertSent(JaTemConta::class, 3);
    }

    public function test_o_e_mail_e_gravado_em_minusculas_e_a_conta_existente_e_achada_em_qualquer_caixa(): void
    {
        $this->cadastrar(['email' => 'JULIA.Teixeira@Exemplo.TEST'])->assertStatus(202);

        $this->assertSame(1, Usuario::where('email', 'julia.teixeira@exemplo.test')->count());
        Mail::assertSent(ConfirmeSeuEmail::class, fn (ConfirmeSeuEmail $m) => $m->hasTo('julia.teixeira@exemplo.test'));

        // O mesmo e-mail em outra caixa é a mesma conta: nada novo nasce, sai JaTemConta.
        $this->cadastrar(['email' => 'julia.TEIXEIRA@exemplo.test'])->assertStatus(202);
        $this->assertSame(1, Usuario::where('email', 'julia.teixeira@exemplo.test')->count());
        Mail::assertSent(JaTemConta::class, fn (JaTemConta $m) => $m->hasTo('julia.teixeira@exemplo.test'));
    }

    public function test_nenhuma_sessao_e_aberta_e_a_conta_nao_entra_sem_confirmar_o_link(): void
    {
        $this->cadastrar(['email' => 'lucas.freitas@exemplo.test'], comoSite: true)->assertStatus(202);

        $lucas = Usuario::where('email', 'lucas.freitas@exemplo.test')->sole();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $lucas->id)->count());
        $this->assertGuest('web');
        $this->comoSite()->getJson('/api/auth/eu')->assertStatus(401);
    }

    public function test_o_cadastro_recusa_os_campos_invalidos_por_campo_e_nada_nasce(): void
    {
        $casos = [
            'nome vazio' => [['nome' => ''], 'nome'],
            'e-mail vazio' => [['email' => ''], 'email'],
            'e-mail sem formato' => [['email' => 'sem-arroba.exemplo.test'], 'email'],
            'senha vazia' => [['senha' => '', 'senha_confirmacao' => ''], 'senha'],
            'senha curta' => [['senha' => 'curta1', 'senha_confirmacao' => 'curta1'], 'senha'],
            'confirmação diferente' => [['senha_confirmacao' => 'Outra-Senha-91'], 'senha_confirmacao'],
            'sem a versão dos termos' => [['termos_versao' => ''], 'termos_versao'],
            'versão de outros termos' => [['termos_versao' => '2020-01-antiga'], 'termos_versao'],
        ];

        $i = 0;
        foreach ($casos as $nome => [$troca, $campo]) {
            // O limite por endereço (5) contaria os casos recusados: zera a contagem a cada caso.
            cache()->flush();
            $email = sprintf('caso%02d.valida@exemplo.test', ++$i);
            $this->cadastrar(array_merge(['email' => $email], $troca))
                ->assertStatus(422)->assertJsonValidationErrors($campo);
            $this->assertSame(0, Usuario::count(), "{$nome}: não podia criar conta.");
        }

        $this->assertSame(0, AceiteTermos::count());
        Mail::assertNothingOutgoing();
    }

    public function test_termos_de_outra_versao_sao_recusados_no_campo_dos_termos(): void
    {
        $this->cadastrar(['termos_versao' => '2020-01-antiga'])->assertStatus(422)
            ->assertJsonValidationErrors('termos_versao');
        $this->assertSame(0, Usuario::count());
    }

    public function test_senha_vazada_e_recusada_no_campo_da_senha(): void
    {
        config(['bovino.senha.conferir_vazamento' => true]);
        $sha = strtoupper(sha1('Cavalo-Azul-77'));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr($sha, 5).':4321', 200)]);

        $this->cadastrar(['senha' => 'Cavalo-Azul-77', 'senha_confirmacao' => 'Cavalo-Azul-77'])
            ->assertStatus(422)->assertJsonValidationErrors('senha');

        $this->assertSame(0, Usuario::count());
        Mail::assertNothingOutgoing();
    }

    public function test_o_limite_de_tres_por_hora_por_e_mail_conta_tambem_quem_ja_tem_conta(): void
    {
        $this->pessoa('Marta Bastos', 'marta.bastos@exemplo.test', 'senha-da-marta-1');

        foreach (range(1, 3) as $n) {
            $this->cadastrar(['email' => 'marta.bastos@exemplo.test'])->assertStatus(202);
        }
        Mail::fake();

        $this->cadastrar(['email' => 'marta.bastos@exemplo.test'])
            ->assertStatus(429)->assertJsonPath('mensagem', 'Muitos cadastros em pouco tempo. Tente de novo mais tarde.');
        Mail::assertNothingOutgoing();

        // O limite por e-mail é de cada e-mail: outro endereço de e-mail ainda passa.
        $this->cadastrar(['email' => 'nilo.pires@exemplo.test'])->assertStatus(202);
    }

    public function test_o_limite_de_cinco_por_hora_por_endereco_vale_para_e_mails_diferentes(): void
    {
        foreach (['oto', 'paula', 'quico', 'rita', 'sara'] as $nome) {
            $this->cadastrar(['nome' => ucfirst($nome).' Silva', 'email' => "{$nome}.silva@exemplo.test"])->assertStatus(202);
        }
        $this->assertSame(5, Usuario::count());

        $this->cadastrar(['nome' => 'Tito Silva', 'email' => 'tito.silva@exemplo.test'])
            ->assertStatus(429)->assertJsonPath('mensagem', 'Muitos cadastros em pouco tempo. Tente de novo mais tarde.');
        $this->assertSame(0, Usuario::where('email', 'tito.silva@exemplo.test')->count());
    }

    // T32 / DA5c: só o formulário completo conta nos dois limites do cadastro.
    public function test_recusa_por_campo_nao_gasta_o_limite_por_e_mail(): void
    {
        $email = 'valdo.teixeira@exemplo.test';

        $this->cadastrar(['email' => $email, 'genero' => ''])->assertStatus(422)->assertJsonValidationErrors('genero');
        $this->cadastrar(['email' => $email, 'termos_versao' => ''])->assertStatus(422)->assertJsonValidationErrors('termos_versao');
        $this->cadastrar(['email' => $email, 'senha_confirmacao' => 'Outra-Senha-91'])->assertStatus(422)->assertJsonValidationErrors('senha_confirmacao');
        $this->assertSame(0, Usuario::count());

        $this->cadastrar(['email' => $email, 'nome' => 'Valdo Teixeira'])->assertStatus(202);
        $this->assertSame(1, Usuario::where('email', $email)->count());
    }

    public function test_recusa_por_campo_nao_gasta_o_limite_por_endereco(): void
    {
        foreach (range(1, 6) as $n) {
            $this->cadastrar(['email' => "recusa{$n}.campo@exemplo.test", 'genero' => ''])->assertStatus(422);
        }

        foreach (['uriel', 'vera', 'wagner', 'xuxa', 'yara'] as $nome) {
            $this->cadastrar(['nome' => ucfirst($nome).' Lopes', 'email' => "{$nome}.lopes@exemplo.test"])->assertStatus(202);
        }
        $this->assertSame(5, Usuario::count());

        $this->cadastrar(['nome' => 'Zeca Lopes', 'email' => 'zeca.lopes@exemplo.test'])
            ->assertStatus(429)->assertJsonPath('mensagem', 'Muitos cadastros em pouco tempo. Tente de novo mais tarde.');
        $this->assertSame(5, Usuario::count());
    }

    public function test_recusa_por_campo_vem_antes_do_limite_e_nao_informa_a_cota(): void
    {
        $email = 'beto.freitas@exemplo.test';

        foreach (range(1, 3) as $n) {
            $this->cadastrar(['email' => $email])->assertStatus(202);
        }

        $this->cadastrar(['email' => $email, 'genero' => ''])->assertStatus(422)->assertJsonValidationErrors('genero');
        $this->cadastrar(['email' => $email, 'nome' => 'B'])->assertStatus(422)->assertJsonValidationErrors('nome');

        $this->cadastrar(['email' => $email])->assertStatus(429);
    }

    // DA5d (muda o sentido do teste da DA5c): a senha recusada pela conferência de vazamento vem antes da contagem
    // e não gasta o `criar-conta`. O limite próprio dela, `conferir-senha`, está em `ConferirSenhaTest`.
    public function test_senha_vazada_nao_conta_no_limite_do_cadastro(): void
    {
        config(['bovino.senha.conferir_vazamento' => true]);
        $sha = strtoupper(sha1('Cavalo-Azul-77'));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr($sha, 5).':4321', 200)]);
        $email = 'dina.moraes@exemplo.test';

        foreach (range(1, 3) as $n) {
            $this->cadastrar(['email' => $email, 'senha' => 'Cavalo-Azul-77', 'senha_confirmacao' => 'Cavalo-Azul-77'])
                ->assertStatus(422)->assertJsonValidationErrors('senha');
        }

        $this->cadastrar(['email' => $email])->assertStatus(202);
        $this->assertSame(1, Usuario::count());
    }
}
