<?php

namespace Tests\Feature\VerticalEquipe;

use App\Models\AceiteTermos;
use App\Models\Convite;
use App\Models\EventoConta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Motorista;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\Travas;
use App\Support\Genero;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\Feature\VerticalEquipe\Apoio\ApoioDaEquipe;
use Tests\TestCase;

/**
 * DA14 (item 5, T45): consultar o convite sem login, aceitar logado e aceitar criando a conta (com o `genero`, PR7). Convite
 * inválido, vencido, cancelado, aceito ou de fazenda apagada dá sempre a mesma resposta; o uso é único. Valores diferentes (R3).
 */
class AceitarConviteTest extends TestCase
{
    use AjudaDaConta, ApoioDaEquipe, RefreshDatabase;

    private Usuario $ana;

    private Fazenda $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        Mail::fake();
        // O driver `database` como na homologação: o `comoSite($cookies)` esquece o driver `array` e perderia a sessão aberta.
        config(['session.driver' => 'database', 'sanctum.stateful' => ['homolog.bovino.agr.br']]);
        $this->ana = $this->gente('Ana Ribeiro', 'ana.ribeiro@exemplo.test', Genero::FEMININO);
        $this->fazenda = $this->fazendaDaDona($this->ana);
    }

    /** @param  array<string,mixed>  $lista */
    private function chavesOrdenadas(array $lista): array
    {
        $chaves = array_keys($lista);
        sort($chaves);

        return $chaves;
    }

    private function consultar(string $token)
    {
        return $this->postJson('/api/convites/consultar', ['token' => $token]);
    }

    private function aceitar(string $token)
    {
        return $this->postJson('/api/convites/aceitar', ['token' => $token]);
    }

    private function corpoDaConta(string $token, array $troca = []): array
    {
        $senha = 'Capim-Santo-47';

        return $troca + [
            'token' => $token, 'nome' => 'Bruno Costa', 'genero' => 'masculino', 'senha' => $senha, 'senha_confirmacao' => $senha,
            'termos_versao' => config('bovino.termos.versao'),
        ];
    }

    private function criarConta(string $token, array $troca = [])
    {
        return $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', $this->corpoDaConta($token, $troca));
    }

    // --- consultar

    public function test_consultar_sem_login_traz_a_fazenda_quem_convidou_o_papel_e_se_a_conta_existe(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->consultar($token));
        $efeitos->nadaNovo('consultar');
        $efeitos->retorno->assertOk()->assertExactJson([
            'fazenda' => ['id' => $this->fazenda->id, 'nome' => 'Fazenda Boa Esperança', 'estado' => 'GO'],
            'vale_ate' => '2026-12-17',
            'convidado_por' => ['nome' => 'Ana Ribeiro'],
            'papel' => 'gerente',
            'email' => 'bruno.costa@exemplo.test',
            'nome' => 'Bruno Costa',
            'conta_existe' => false,
        ]);

        $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $this->consultar($token)->assertOk()->assertJsonPath('conta_existe', true);
    }

    public function test_o_consultar_traz_o_id_da_fazenda_do_convite_mesmo_com_outra_fazenda_de_nome_igual(): void
    {
        $gemea = $this->fazendaDaDona($this->ana, 'Fazenda Boa Esperança', 'GO', '11144477735');
        $this->assertNotSame($this->fazenda->id, $gemea->id);
        $token = $this->tokenNovo();
        $this->conviteGravado($gemea, $this->ana, 'bruno.costa@exemplo.test', $token);

        $this->consultar($token)->assertOk()->assertJsonPath('fazenda.id', $gemea->id)->assertJsonPath('fazenda.nome', $this->fazenda->nome);

        $this->consultar($this->tokenNovo())->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO)->assertJsonMissingPath('fazenda');
    }

    public function test_o_vale_ate_do_consultar_e_o_dia_no_horario_da_fazenda_o_mesmo_do_email(): void
    {
        // 17/12 às 04:00 UTC é 17/12 em Brasília e 16/12 às 23:00 no Acre.
        Carbon::setTestNow('2026-12-10 04:00:00');
        $acre = $this->fazendaDaDona($this->ana, 'Fazenda do Acre', 'AC', '11144477735');
        $token = $this->tokenNovo();
        $this->conviteGravado($acre, $this->ana, 'bruno.costa@exemplo.test', $token);

        $this->consultar($token)->assertOk()->assertJsonPath('fazenda.estado', 'AC')->assertJsonPath('vale_ate', '2026-12-16');
    }

    public function test_consultar_o_convite_de_produtor_traz_o_papel_dono_sem_genero(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $token, ['papel' => 'dono', 'nome' => 'Carla Dias']);

        $this->consultar($token)->assertOk()->assertJsonPath('papel', 'dono')->assertJsonPath('nome', 'Carla Dias');
    }

    /** @return array<string,string> motivo => token do convite que não vale (todos para o mesmo e-mail, sem conta) */
    private function convitesQueNaoValem(): array
    {
        $email = 'novato.sem.conta@exemplo.test';
        $quem = $this->ana;
        $tokens = [];

        $tokens['token que não existe'] = $this->tokenNovo();

        $tokens['vencido'] = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $quem, $email, $tokens['vencido'], ['expira_em' => now()->subMinute()]);

        $tokens['cancelado'] = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $quem, $email, $tokens['cancelado'], ['situacao' => 'cancelado', 'cancelado_por_id' => $quem->id, 'cancelado_em' => now()]);

        $tokens['aceito'] = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $quem, $email, $tokens['aceito'], ['situacao' => 'aceito', 'aceito_por_id' => $quem->id, 'aceito_em' => now()]);

        $apagada = $this->fazendaDaDona($quem, 'Fazenda Fechada', 'MT', '11144477735');
        $tokens['fazenda apagada'] = $this->tokenNovo();
        $this->conviteGravado($apagada, $quem, $email, $tokens['fazenda apagada']);
        $apagada->forceFill(['apagada_em' => now(), 'apagada_por_id' => $quem->id])->save();

        return $tokens;
    }

    public function test_convite_que_nao_vale_da_sempre_a_mesma_resposta_ao_consultar_aceitar_e_criar_a_conta(): void
    {
        $outraPessoa = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $respostas = [];

        foreach ($this->convitesQueNaoValem() as $motivo => $token) {
            $efeitos = Efeitos::de(fn () => [
                'consultar' => $this->consultar($token),
                // Quem aceita aqui é de outro e-mail: o convite que não vale responde igual, sem dizer "outro e-mail".
                'aceitar' => $this->como($outraPessoa)->aceitar($token),
            ]);
            $efeitos->nadaNovo("{$motivo}: consultar e aceitar");
            $criando = Efeitos::de(fn () => $this->criarConta($token));
            $criando->nadaNovo("{$motivo}: aceitar criando a conta");

            foreach ([...$efeitos->retorno, 'criar' => $criando->retorno] as $rota => $resposta) {
                $resposta->assertStatus(422);
                $respostas["{$motivo}/{$rota}"] = [$resposta->getStatusCode(), $resposta->json()];
            }
        }

        $this->assertCount(15, $respostas);
        $this->assertSame([[422, ['mensagem' => self::MENSAGEM_DO_CONVITE_INVALIDO]]], array_values(array_unique($respostas, SORT_REGULAR)));
        $this->assertSame(0, Papel::where('usuario_id', $outraPessoa->id)->count());
        $this->assertSame(0, Usuario::where('email', 'novato.sem.conta@exemplo.test')->count());
    }

    public function test_o_convite_vale_ate_7_dias_e_recusa_a_partir_dai(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        Carbon::setTestNow('2026-12-17 11:59:00');
        $this->consultar($token)->assertOk();

        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->consultar($token)->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
    }

    // --- aceitar logado

    public function test_aceitar_logado_com_o_email_certo_cria_o_papel_do_convite_e_grava_membro_entrou(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->como($bruno)->aceitar($token));
        $efeitos->exatamente(['papeis' => 1], ['membro_entrou'], 'aceitar logado');
        $efeitos->retorno->assertOk()->assertJsonPath('fazenda.id', $this->fazenda->id)->assertJsonPath('fazenda.papel', 'gerente');
        $this->assertSame(['estado', 'fuso', 'id', 'nome', 'papel'], $this->chavesOrdenadas($efeitos->retorno->json('fazenda')), 'as chaves do POST /api/fazendas');
        $this->assertSame('America/Sao_Paulo', $efeitos->retorno->json('fazenda.fuso'));

        $papel = Papel::where('usuario_id', $bruno->id)->sole();
        $this->assertSame($this->fazenda->id, $papel->fazenda_id);
        $this->assertSame('gerente', $papel->papel);
        $this->assertTrue($papel->ativo);
        $this->assertSame($this->ana->id, $papel->concedido_por_id);
        $this->assertSame($convite->id, $papel->convite_id);

        $convite->refresh();
        $this->assertSame('aceito', $convite->situacao);
        $this->assertSame($bruno->id, $convite->aceito_por_id);
        $this->assertSame('2026-12-10 12:00:00', $convite->aceito_em->format('Y-m-d H:i:s'));

        $evento = EventoDominio::where('tipo', 'membro_entrou')->sole();
        $this->assertSame($this->fazenda->id, $evento->fazenda_id);
        $this->assertSame($bruno->id, $evento->usuario_id);
    }

    public function test_aceitar_o_convite_de_produtor_cria_o_papel_dono(): void
    {
        $carla = $this->pessoa('Carla Dias', 'carla.dias@exemplo.test');
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'carla.dias@exemplo.test', $token, ['papel' => 'dono', 'nome' => 'Carla Dias']);

        $this->como($carla)->aceitar($token)->assertOk()->assertJsonPath('fazenda.papel', 'dono');

        $this->assertSame('dono', Papel::where('usuario_id', $carla->id)->sole()->papel);
    }

    public function test_aceitar_logado_com_outro_email_recusa_e_o_convite_continua_pendente(): void
    {
        $diego = $this->pessoa('Diego Melo', 'diego.melo@exemplo.test');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->como($diego)->aceitar($token));
        $efeitos->nadaNovo('aceitar com outro e-mail');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Este convite é para outro e-mail.');

        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Papel::where('usuario_id', $diego->id)->count());
    }

    public function test_quem_ja_esta_na_equipe_nao_aceita_de_novo(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $this->papelDe($bruno, $this->fazenda, 'gerente');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->como($bruno)->aceitar($token));
        $efeitos->nadaNovo('já faz parte');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Você já faz parte da equipe desta fazenda.');
        $this->assertSame('pendente', $convite->fresh()->situacao);
    }

    public function test_aceitar_sem_login_e_recusado(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $this->aceitar($token)->assertUnauthorized();
        $this->assertSame('pendente', Convite::sole()->situacao);
    }

    public function test_o_convite_e_de_uso_unico_mesmo_depois_de_a_pessoa_ser_tirada(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);
        $this->como($bruno)->aceitar($token)->assertOk();

        $efeitos = Efeitos::de(fn () => $this->aceitar($token));
        $efeitos->nadaNovo('aceitar o convite já aceito');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);

        // Tirado da equipe, o mesmo link não o traz de volta: só um convite novo.
        $this->encerrar(Papel::where('usuario_id', $bruno->id)->sole());
        $volta = Efeitos::de(fn () => $this->aceitar($token));
        $volta->nadaNovo('o link usado depois de tirado');
        $volta->retorno->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
        $this->assertSame(0, Papel::ativos()->where('usuario_id', $bruno->id)->count());
    }

    // --- aceitar criando a conta

    /** @return array<string,array{0:string,1:string,2:string,3:string}> */
    public static function generos(): array
    {
        return [
            'feminino' => ['feminino', 'Elisa Prado', 'elisa.prado@exemplo.test', 'Pedra-Azul-58'],
            'masculino' => ['masculino', 'Fabio Lins', 'fabio.lins@exemplo.test', 'Vento-Norte-23'],
        ];
    }

    #[DataProvider('generos')]
    public function test_aceitar_criando_a_conta_cria_conta_confirmada_aceite_papel_e_abre_a_sessao(string $genero, string $nome, string $email, string $senha): void
    {
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, $email, $token, ['nome' => $nome]);

        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => $nome, 'genero' => $genero, 'senha' => $senha, 'senha_confirmacao' => $senha]));
        $efeitos->exatamente(['aceites_termos' => 1, 'papeis' => 1, 'usuarios' => 1], ['membro_entrou'], 'aceitar criando a conta', ['conta_criada', 'termos_aceitos', 'email_confirmado']);
        $resposta = $efeitos->retorno->assertCreated()->assertJsonPath('fazenda.id', $this->fazenda->id)->assertJsonPath('fazenda.papel', 'gerente');
        $this->assertSame(['estado', 'fuso', 'id', 'nome', 'papel'], $this->chavesOrdenadas($resposta->json('fazenda')), 'as chaves do POST /api/fazendas');

        $conta = Usuario::where('email', $email)->sole();
        $this->assertSame($nome, $conta->nome);
        $this->assertSame($genero, $conta->genero, 'a conta nasce com o gênero mandado (PR7)');
        $this->assertNotNull($conta->email_confirmado_em, 'o convite chegou ao e-mail: a conta já nasce confirmada');
        $this->assertTrue(password_verify($senha, $conta->senha));

        $this->assertSame(config('bovino.termos.versao'), AceiteTermos::where('usuario_id', $conta->id)->sole()->versao);
        $tipos = EventoConta::where('usuario_id', $conta->id)->pluck('tipo')->sort()->values()->all();
        $this->assertSame(['conta_criada', 'email_confirmado', 'termos_aceitos'], $tipos);

        $papel = Papel::where('usuario_id', $conta->id)->sole();
        $this->assertSame([$this->fazenda->id, 'gerente', $this->ana->id, $convite->id], [$papel->fazenda_id, $papel->papel, $papel->concedido_por_id, $papel->convite_id]);
        $convite->refresh();
        $this->assertSame('aceito', $convite->situacao);
        $this->assertSame($conta->id, $convite->aceito_por_id);
        $this->assertSame($conta->id, EventoDominio::where('tipo', 'membro_entrou')->sole()->usuario_id);
        Mail::assertNothingSent();

        // A sessão abriu (P3): o cookie da resposta já enxerga a pessoa e a fazenda.
        $cookie = $resposta->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie, 'aceitar criando a conta abre a sessão em cookie');
        $cookies = [config('session.cookie') => CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false))];
        $eu = $this->comoSite($cookies)->getJson('/api/auth/eu')->assertOk();
        $this->assertSame($email, $eu->json('usuario.email'));
        $this->assertSame([$this->fazenda->id], array_column($eu->json('fazendas'), 'id'));
    }

    public function test_aceitar_criando_a_conta_sem_genero_ou_com_genero_que_nao_vale_recusa_e_nada_nasce(): void
    {
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'gina.alves@exemplo.test', $token, ['nome' => 'Gina Alves']);

        foreach (['sem o campo' => null, 'vazio' => '', 'outro valor' => 'outro', 'com maiúscula' => 'Feminino'] as $caso => $genero) {
            $corpo = $this->corpoDaConta($token, ['nome' => 'Gina Alves']);
            $genero === null ? $corpo = array_diff_key($corpo, ['genero' => 1]) : $corpo['genero'] = $genero;

            $efeitos = Efeitos::de(fn () => $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', $corpo));
            $efeitos->nadaNovo("gênero {$caso}");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        }

        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Usuario::where('email', 'gina.alves@exemplo.test')->count());
        $this->assertSame(0, Papel::whereNotNull('convite_id')->count());
    }

    public function test_os_campos_sao_conferidos_antes_de_olhar_o_convite_e_antes_do_email_que_ja_tem_conta(): void
    {
        // Sem o gênero e com um convite que não existe: a resposta é a do campo, como no cadastro.
        $corpo = array_diff_key($this->corpoDaConta($this->tokenNovo()), ['genero' => 1]);

        $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', $corpo)
            ->assertStatus(422)->assertJsonPath('errors.genero.0', 'Escolha o gênero.');

        // Convite que não vale, cancelado, vencido e e-mail que já tem conta: o campo vem antes de todos.
        $this->pessoa('Hugo Maia', 'hugo.maia@exemplo.test', 'senha-do-hugo-5');
        foreach ($this->convitesQueNaoValem() + ['e-mail com conta' => $this->tokenNovo()] as $motivo => $token) {
            if ($motivo === 'e-mail com conta') {
                $this->conviteGravado($this->fazenda, $this->ana, 'hugo.maia@exemplo.test', $token);
            }
            $efeitos = Efeitos::de(fn () => $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', array_diff_key($this->corpoDaConta($token), ['genero' => 1])));
            $efeitos->nadaNovo("campo antes do convite: {$motivo}");
            $efeitos->retorno->assertStatus(422)->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        }
    }

    public function test_aceitar_criando_a_conta_com_email_que_ja_tem_conta_recusa(): void
    {
        $this->pessoa('Hugo Maia', 'hugo.maia@exemplo.test', 'senha-do-hugo-5');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'hugo.maia@exemplo.test', $token, ['nome' => 'Hugo Maia']);

        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => 'Hugo Maia']));
        $efeitos->nadaNovo('e-mail que já tem conta');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Já existe uma conta com este e-mail. Entre para aceitar.');

        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertTrue(password_verify('senha-do-hugo-5', Usuario::where('email', 'hugo.maia@exemplo.test')->sole()->senha), 'a conta que existia não mudou');
    }

    // --- a senha de quem cria a conta pelo convite (DA5: o quarto lugar da `SenhaNova`)

    /** @return array<string, array{string, string}> */
    public static function senhasRecusadas(): array
    {
        return [
            'senha curta' => ['curta7!', 'A senha precisa ter pelo menos 8 caracteres.'],
            'senha vazada' => ['Cavalo-Azul-77', 'Essa senha é muito comum e fácil de adivinhar. Crie uma senha mais forte.'],
        ];
    }

    #[DataProvider('senhasRecusadas')]
    public function test_aceitar_criando_a_conta_recusa_a_senha_curta_ou_vazada_e_nada_nasce(string $senha, string $frase): void
    {
        // O serviço de senhas vazadas responde de mentira, sem rede: a cauda do hash da `Cavalo-Azul-77`; a boa nunca aparece.
        config(['bovino.senha.conferir_vazamento' => true]);
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr(strtoupper(sha1('Cavalo-Azul-77')), 5).':4321', 200)]);
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'karen.lopes@exemplo.test', $token, ['nome' => 'Karen Lopes']);

        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => 'Karen Lopes', 'senha' => $senha, 'senha_confirmacao' => $senha]));

        $efeitos->nadaNovo('senha recusada');
        $efeitos->retorno->assertStatus(422)->assertJsonValidationErrors('senha')->assertJsonPath('errors.senha.0', $frase);
        $this->assertSame(0, Usuario::where('email', 'karen.lopes@exemplo.test')->count());
        $this->assertSame(0, Papel::where('fazenda_id', $this->fazenda->id)->where('papel', 'gerente')->count());
        $this->assertSame(0, AceiteTermos::count());
        $this->assertSame('pendente', $convite->fresh()->situacao, 'o convite continua pendente');

        // A mesma conta, com a senha boa, ainda aceita o convite.
        $this->criarConta($token, ['nome' => 'Karen Lopes'])->assertCreated();
    }

    public function test_a_senha_curta_vem_na_mesma_resposta_dos_outros_campos_errados(): void
    {
        // A validação dos campos (inclusive o tamanho da senha) vem junta, antes de olhar o convite e o serviço de fora.
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'nara.dias@exemplo.test', $token, ['nome' => 'Nara Dias']);

        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => 'N', 'senha' => 'curta7!', 'senha_confirmacao' => 'curta7!']));

        $efeitos->nadaNovo('campos errados');
        $efeitos->retorno->assertStatus(422)->assertJsonValidationErrors(['nome', 'senha'])
            ->assertJsonPath('errors.senha.0', 'A senha precisa ter pelo menos 8 caracteres.');
    }

    public function test_a_senha_vazada_sem_conferencia_ligada_passa_e_a_curta_nao(): void
    {
        // Controle: com a conferência de vazamento desligada só a regra do tamanho vale.
        config(['bovino.senha.conferir_vazamento' => false]);
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'lia.neves@exemplo.test', $token, ['nome' => 'Lia Neves']);

        $this->criarConta($token, ['nome' => 'Lia Neves', 'senha' => 'curta7!', 'senha_confirmacao' => 'curta7!'])->assertStatus(422);
        $this->criarConta($token, ['nome' => 'Lia Neves', 'senha' => 'Cavalo-Azul-77', 'senha_confirmacao' => 'Cavalo-Azul-77'])->assertCreated();
    }

    public function test_aceitar_criando_a_conta_so_vale_do_endereco_do_site(): void
    {
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'iara.rocha@exemplo.test', $token, ['nome' => 'Iara Rocha']);

        $efeitos = Efeitos::de(fn () => $this->postJson('/api/convites/aceitar-criando-conta', $this->corpoDaConta($token, ['nome' => 'Iara Rocha'])));
        $efeitos->nadaNovo('fora do endereço do site');
        // A conferência e a frase são as do login (AuthController): a mesma peça, não uma cópia.
        $login = $this->postJson('/api/auth/login', ['identificador' => 'ana.ribeiro@exemplo.test', 'senha' => 'senha-de-ana-91'])->assertStatus(403);
        $this->assertNotSame('', (string) $login->json('mensagem'));
        $efeitos->retorno->assertStatus(403);
        $this->assertSame($login->json(), $efeitos->retorno->json(), 'a mesma resposta do login fora do site');

        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Usuario::where('email', 'iara.rocha@exemplo.test')->count());
    }

    public function test_o_uso_unico_vale_tambem_para_aceitar_criando_a_conta(): void
    {
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'julia.reis@exemplo.test', $token, ['nome' => 'Julia Reis']);
        $this->criarConta($token, ['nome' => 'Julia Reis'])->assertCreated();

        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => 'Julia Reis']));
        $efeitos->nadaNovo('segunda vez');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
        $this->assertSame(1, Usuario::where('email', 'julia.reis@exemplo.test')->count());
    }

    // --- o limite de usar um link (DA5: 20 por minuto por endereço)

    public function test_consultar_conta_no_limite_de_20_links_por_minuto(): void
    {
        foreach (range(1, 20) as $n) {
            $this->consultar($this->tokenNovo())->assertStatus(422);
        }

        $efeitos = Efeitos::de(fn () => $this->consultar($this->tokenNovo()));
        $efeitos->nadaNovo('o 21º link no minuto');
        $efeitos->retorno->assertStatus(429);

        Carbon::setTestNow('2026-12-10 12:01:05');
        $this->consultar($this->tokenNovo())->assertStatus(422);
    }

    public function test_o_usar_link_vale_tambem_no_aceitar_e_no_aceitar_criando_a_conta_e_conta_junto(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $semGenero = fn () => $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', array_diff_key($this->corpoDaConta($this->tokenNovo()), ['genero' => 1]));

        // 20 pedidos no minuto, divididos entre as três rotas, do mesmo endereço (o pedido sem gênero não gasta o criar conta).
        foreach (range(1, 7) as $n) {
            $this->consultar($this->tokenNovo())->assertStatus(422);
        }
        foreach (range(1, 7) as $n) {
            $this->como($bruno)->aceitar($this->tokenNovo())->assertStatus(422);
        }
        foreach (range(1, 6) as $n) {
            $semGenero()->assertStatus(422)->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        }

        foreach (['consultar' => fn () => $this->consultar($this->tokenNovo()), 'aceitar' => fn () => $this->como($bruno)->aceitar($this->tokenNovo()), 'aceitar-criando-conta' => $semGenero] as $rota => $pedido) {
            $efeitos = Efeitos::de($pedido);
            $efeitos->nadaNovo("o 21º link no minuto: {$rota}");
            $efeitos->retorno->assertStatus(429);
        }

        Carbon::setTestNow('2026-12-10 12:01:05');
        $this->como($bruno)->aceitar($this->tokenNovo())->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
    }

    public function test_aceitar_criando_a_conta_conta_no_limite_de_criar_conta_por_endereco_so_com_os_campos_completos(): void
    {
        // Pedido incompleto não gasta o limite: dez deles e o completo ainda passa pela validação do convite.
        foreach (range(1, 4) as $n) {
            $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', array_diff_key($this->corpoDaConta($this->tokenNovo()), ['genero' => 1]))->assertStatus(422)->assertJsonPath('errors.genero.0', 'Escolha o gênero.');
        }

        // 5 pedidos completos por hora por endereço (o convite aqui não existe: o pedido conta mesmo assim).
        foreach (range(1, 5) as $n) {
            $this->criarConta($this->tokenNovo(), ['nome' => "Pessoa {$n}"])->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
        }
        $efeitos = Efeitos::de(fn () => $this->criarConta($this->tokenNovo()));
        $efeitos->nadaNovo('o 6º pedido completo na hora');
        $efeitos->retorno->assertStatus(429)->assertJsonPath('mensagem', 'Muitos cadastros em pouco tempo. Tente de novo mais tarde.');

        // Já recusado pelo limite, o incompleto continua respondendo pelo campo.
        $this->comoSite()->postJson('/api/convites/aceitar-criando-conta', array_diff_key($this->corpoDaConta($this->tokenNovo()), ['genero' => 1]))->assertStatus(422);

        Carbon::setTestNow('2026-12-10 13:01:00');
        $this->criarConta($this->tokenNovo())->assertStatus(422)->assertJsonPath('mensagem', self::MENSAGEM_DO_CONVITE_INVALIDO);
    }

    public function test_aceitar_criando_a_conta_conta_no_limite_de_criar_conta_por_email_do_convite(): void
    {
        $this->pessoa('Hugo Maia', 'hugo.maia@exemplo.test', 'senha-do-hugo-5');
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'hugo.maia@exemplo.test', $token, ['nome' => 'Hugo Maia']);

        // 3 por hora por e-mail: o e-mail é o do convite, e o pedido conta mesmo quando a conta já existe.
        foreach (range(1, 3) as $n) {
            $this->criarConta($token, ['nome' => 'Hugo Maia'])->assertStatus(422)->assertJsonPath('mensagem', 'Já existe uma conta com este e-mail. Entre para aceitar.');
        }
        $efeitos = Efeitos::de(fn () => $this->criarConta($token, ['nome' => 'Hugo Maia']));
        $efeitos->nadaNovo('o 4º pedido do mesmo e-mail na hora');
        $efeitos->retorno->assertStatus(429);
    }

    /** AL8: quem é dono de fazenda não entra como gerente com o mesmo login; o convite segue aberto; deixou de ser dono, aceita. */
    public function test_conta_dona_nao_aceita_convite_de_gerente_e_o_convite_continua_aberto(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $propria = $this->fazendaDaDona($bruno, 'Fazenda do Bruno', 'MS', '11144477735');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->como($bruno)->aceitar($token));
        $efeitos->nadaNovo('conta dona aceita convite de gerente');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é dona da Fazenda do Bruno e não entra como gerente em outra fazenda. Aceite o convite com outro e-mail.');
        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Papel::where('usuario_id', $bruno->id)->where('fazenda_id', $this->fazenda->id)->count());

        // Deixou de ser dono (o papel encerrado): o mesmo convite vale.
        $this->encerrar(Papel::where('usuario_id', $bruno->id)->where('fazenda_id', $propria->id)->sole());
        $this->como($bruno)->aceitar($token)->assertOk()->assertJsonPath('fazenda.papel', 'gerente');
        $this->assertSame('aceito', $convite->fresh()->situacao);
    }

    public function test_conta_sem_fazenda_aceita_o_convite_de_gerente_e_conta_nova_passa(): void
    {
        $diego = $this->pessoa('Diego Melo', 'diego.melo@exemplo.test');
        $token = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'diego.melo@exemplo.test', $token);
        $this->como($diego)->aceitar($token)->assertOk()->assertJsonPath('fazenda.papel', 'gerente');

        $novo = $this->tokenNovo();
        $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $novo);
        $this->criarConta($novo)->assertStatus(201);
    }

    /** AL8 e INV-028: a conferência "é dono?" vem depois da trava da conta; a fazenda que nasce enquanto o aceite espera a trava vale. */
    public function test_a_conferencia_de_dono_vem_depois_da_trava_da_conta(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'bruno.costa@exemplo.test', $token);

        // Quem tinha a trava da conta (a criação de fazenda) grava o papel de dono enquanto o aceite espera nela.
        $criaAFazenda = fn () => $this->fazendaDaDona($bruno, 'Fazenda do Bruno', 'MS', '11144477735');
        $this->app->bind(Travas::class, fn () => new class($criaAFazenda) extends Travas
        {
            public function __construct(private \Closure $criaAFazenda) {}

            public function conta(int $id): void
            {
                parent::conta($id);
                ($this->criaAFazenda)();
            }
        });

        $this->como($bruno)->aceitar($token)->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta conta é dona da Fazenda do Bruno e não entra como gerente em outra fazenda. Aceite o convite com outro e-mail.');
        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Papel::where('usuario_id', $bruno->id)->where('fazenda_id', $this->fazenda->id)->count());
    }

    /** AL8: quem é gerente de uma fazenda não entra como dono de outra; o convite segue aberto; sem ser gerente, aceita. */
    public function test_conta_gerente_nao_aceita_convite_de_dono_e_o_convite_continua_aberto(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $papelGerente = Papel::create(['usuario_id' => $bruno->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'gerente']);
        $carla = $this->pessoa('Carla Dias', 'carla.dias@exemplo.test');
        $deCarla = $this->fazendaDaDona($carla, 'Fazenda da Carla', 'MS', '11144477735');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($deCarla, $carla, 'bruno.costa@exemplo.test', $token, ['papel' => 'dono']);

        $efeitos = Efeitos::de(fn () => $this->como($bruno)->aceitar($token));
        $efeitos->nadaNovo('conta gerente aceita convite de dono');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda Boa Esperança e não entra como produtor em outra fazenda. Aceite o convite com outro e-mail.');
        $this->assertSame('pendente', $convite->fresh()->situacao);

        // Deixou de ser gerente: o mesmo convite vale.
        $this->encerrar($papelGerente, 'saiu');
        $this->como($bruno)->aceitar($token)->assertOk()->assertJsonPath('fazenda.papel', 'dono');
    }

    /** AL8: o aceite de convite de dono também trava a conta antes de conferir; o papel de gerente que nasce enquanto espera vale. */
    public function test_a_conferencia_de_gerente_no_aceite_de_dono_vem_depois_da_trava_da_conta(): void
    {
        $bruno = $this->pessoa('Bruno Costa', 'bruno.costa@exemplo.test');
        $carla = $this->pessoa('Carla Dias', 'carla.dias@exemplo.test');
        $deCarla = $this->fazendaDaDona($carla, 'Fazenda da Carla', 'MS', '11144477735');
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($deCarla, $carla, 'bruno.costa@exemplo.test', $token, ['papel' => 'dono']);
        $fazenda = $this->fazenda;
        $this->app->bind(Travas::class, fn () => new class(fn () => Papel::create(['usuario_id' => $bruno->id, 'fazenda_id' => $fazenda->id, 'papel' => 'gerente'])) extends Travas
        {
            public function __construct(private \Closure $grava) {}

            public function conta(int $id): void
            {
                parent::conta($id);
                ($this->grava)();
            }
        });

        $this->como($bruno)->aceitar($token)->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de gerente da Fazenda Boa Esperança e não entra como produtor em outra fazenda. Aceite o convite com outro e-mail.');
        $this->assertSame('pendente', $convite->fresh()->situacao);
    }

    /** FM7 = A: a conta de motorista não entra na equipe de uma fazenda; o convite segue aberto para outro e-mail. */
    public function test_a_conta_de_motorista_nao_aceita_convite_e_o_convite_continua_pendente(): void
    {
        $carlos = $this->gente('Carlos Frota', 'carlos.frota@exemplo.test');
        Motorista::create(['usuario_id' => $carlos->id, 'documento' => '52998224725', 'status' => 'aprovado']);
        $token = $this->tokenNovo();
        $convite = $this->conviteGravado($this->fazenda, $this->ana, 'carlos.frota@exemplo.test', $token);

        $efeitos = Efeitos::de(fn () => $this->como($carlos)->aceitar($token));
        $efeitos->nadaNovo('aceitar o convite sendo motorista');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta é de motorista e não entra na equipe de uma fazenda. Aceite o convite com outro e-mail.');

        $this->assertSame('pendente', $convite->fresh()->situacao);
        $this->assertSame(0, Papel::where('usuario_id', $carlos->id)->count());
    }
}
