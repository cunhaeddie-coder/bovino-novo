<?php

namespace Tests\Feature\VerticalConta;

use App\Models\EventoConta;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Termos e o porteiro dos termos (DA8 do PLAN.md da etapa 3, item 3): a leitura sem login, o aceite com a versão
 * e os dois hashes, o 409 `termos_pendentes` só para requisição do site e as rotas que ficam livres.
 */
class TermosTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SENHA = 'senha-antiga-1';

    private const NAVEGADOR = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const IP = '203.0.113.47';

    private Usuario $ana;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'session.driver' => 'database',
            'sanctum.stateful' => ['homolog.bovino.agr.br'],
            'cors.allowed_origins' => [self::SITE],
        ]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', self::SENHA);
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Esperança']);
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $this->fazenda = $fazenda->id;
    }

    private function versao(): string
    {
        return config('bovino.termos.versao');
    }

    private function hashDoArquivo(string $arquivo): string
    {
        return hash_file('sha256', resource_path('termos/'.$this->versao().'/'.$arquivo));
    }

    private function entrar(): array
    {
        return $this->entrarPeloSite('ana.ribeiro@exemplo.test', self::SENHA, self::NAVEGADOR);
    }

    /** Aceite gravado direto no banco, só para quem precisa dele como ponto de partida. */
    private function gravarAceite(Usuario $usuario, string $versao): void
    {
        DB::table('aceites_termos')->insert([
            'usuario_id' => $usuario->id,
            'versao' => $versao,
            'hash_termos' => str_repeat('a', 64),
            'hash_privacidade' => str_repeat('b', 64),
            'aceito_em' => now(),
            'ip' => self::IP,
            'user_agent' => self::NAVEGADOR,
        ]);
    }

    public function test_le_a_versao_e_os_blocos_sem_login(): void
    {
        $resposta = $this->getJson('/api/termos')->assertOk();

        $resposta->assertJsonPath('versao', $this->versao());
        $resposta->assertJsonStructure([
            'versao', 'publicado_em', 'homologacao',
            'termos' => ['titulo', 'blocos' => [['tipo', 'texto']]],
            'privacidade' => ['titulo', 'blocos' => [['tipo', 'texto']]],
        ]);
        $this->assertTrue($resposta->json('homologacao'));
        foreach (['termos', 'privacidade'] as $texto) {
            $this->assertNotSame('', trim($resposta->json("{$texto}.titulo")));
            $this->assertNotEmpty($resposta->json("{$texto}.blocos"));
            foreach ($resposta->json("{$texto}.blocos") as $bloco) {
                $this->assertNotSame('', trim($bloco['tipo']));
                $this->assertNotSame('', trim($bloco['texto']));
                $this->assertStringNotContainsString('<', $bloco['texto'], 'a API não manda HTML');
            }
        }
    }

    public function test_a_politica_traz_a_linha_do_genero_e_nenhum_bloco_diz_dono(): void
    {
        $resposta = $this->getJson('/api/termos')->assertOk();

        $blocos = collect($resposta->json('privacidade.blocos'))->pluck('texto');
        $this->assertTrue(
            $blocos->contains('o seu gênero (masculino ou feminino), para escrever as frases do sistema no masculino ou no feminino;'),
            'a política traz a linha do gênero da DA8c',
        );

        foreach (['termos', 'privacidade'] as $texto) {
            foreach ($resposta->json("{$texto}.blocos") as $bloco) {
                $this->assertDoesNotMatchRegularExpression('/donos?/iu', $bloco['texto'], "o texto de {$texto} não diz mais \"dono\": {$bloco['texto']}");
            }
        }

        $termos = collect($resposta->json('termos.blocos'))->pluck('texto');
        $this->assertTrue($termos->contains(fn (string $t) => str_contains($t, 'O produtor pode convidar outras pessoas para a equipe, como produtor ou como gerente.')));
    }

    public function test_o_endereco_do_suporte_entra_no_lugar_da_marca(): void
    {
        config(['bovino.email.suporte' => 'ajuda@bovino.test']);

        $resposta = $this->getJson('/api/termos')->assertOk();

        foreach (['termos', 'privacidade'] as $texto) {
            $todos = collect($resposta->json("{$texto}.blocos"))->pluck('texto')->implode(' ');
            $this->assertStringContainsString('escreva ao suporte pelo e-mail ajuda@bovino.test.', $todos);
            $this->assertStringNotContainsString('{email_suporte}', $todos);
        }
    }

    public function test_sem_endereco_configurado_traz_o_aviso_e_registra_o_log(): void
    {
        config(['bovino.email.suporte' => null]);
        Log::spy();

        $resposta = $this->getJson('/api/termos')->assertOk();

        $todos = collect($resposta->json('termos.blocos'))->pluck('texto')->implode(' ');
        $this->assertStringContainsString('(endereço do suporte ainda não configurado)', $todos);
        $this->assertStringNotContainsString('{email_suporte}', $todos);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_o_hash_do_aceite_e_o_do_arquivo_com_qualquer_endereco(): void
    {
        $esperado = [$this->hashDoArquivo('termos-de-uso.md'), $this->hashDoArquivo('politica-de-privacidade.md')];

        foreach (['primeiro@bovino.test', 'segundo@outro.test'] as $email) {
            config(['bovino.email.suporte' => $email]);
            DB::table('aceites_termos')->delete();
            $this->comoSite($this->entrar())->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();

            $aceite = DB::table('aceites_termos')->where('usuario_id', $this->ana->id)->sole();
            $this->assertSame($esperado[0], $aceite->hash_termos);
            $this->assertSame($esperado[1], $aceite->hash_privacidade);
        }
    }

    public function test_aceitar_grava_a_versao_os_dois_hashes_o_endereco_e_o_navegador(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)
            ->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->withHeader('User-Agent', self::NAVEGADOR)
            ->postJson('/api/termos/aceitar', ['versao' => $this->versao()])
            ->assertOk();

        $aceite = DB::table('aceites_termos')->where('usuario_id', $this->ana->id)->sole();
        $this->assertSame($this->versao(), $aceite->versao);
        $this->assertSame($this->hashDoArquivo('termos-de-uso.md'), $aceite->hash_termos);
        $this->assertSame($this->hashDoArquivo('politica-de-privacidade.md'), $aceite->hash_privacidade);
        $this->assertNotSame($aceite->hash_termos, $aceite->hash_privacidade);
        $this->assertSame(self::IP, $aceite->ip);
        $this->assertSame(self::NAVEGADOR, $aceite->user_agent);
        $this->assertNotNull($aceite->aceito_em);

        $evento = EventoConta::where('usuario_id', $this->ana->id)->where('tipo', 'termos_aceitos')->sole();
        $this->assertSame($this->ana->id, $evento->autor_id);
    }

    public function test_aceitar_de_novo_nao_duplica_o_aceite_nem_o_evento(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();
        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();

        $this->assertSame(1, DB::table('aceites_termos')->where('usuario_id', $this->ana->id)->count());
        $this->assertSame(1, EventoConta::where('usuario_id', $this->ana->id)->where('tipo', 'termos_aceitos')->count());
    }

    public function test_versao_diferente_da_atual_recusa_e_nada_e_gravado(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => '2025-01-antiga'])
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Os termos mudaram. Leia a versão atual.');
        $this->comoSite($cookie)->postJson('/api/termos/aceitar', [])->assertStatus(422);

        $this->assertSame(0, DB::table('aceites_termos')->count());
        $this->assertSame(0, EventoConta::where('tipo', 'termos_aceitos')->count());
    }

    public function test_aceitar_pede_login_e_a_leitura_nao(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertStatus(401);
        $this->getJson('/api/termos')->assertOk();
        $this->assertSame(0, DB::table('aceites_termos')->count());
    }

    public function test_aceite_de_uma_pessoa_nao_vale_para_outra(): void
    {
        $bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        $this->gravarAceite($bia, $this->versao());
        $cookie = $this->entrar();

        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'termos_pendentes');
    }

    public function test_o_porteiro_barra_o_site_sem_aceite_na_operacao_e_nas_rotas_dos_require(): void
    {
        $cookie = $this->entrar();

        // Dentro do `routes/api.php`.
        $this->comoSite($cookie)->getJson('/api/compras?fazenda_id='.$this->fazenda)
            ->assertStatus(409)
            ->assertExactJson([
                'mensagem' => 'Aceite a versão nova dos termos para continuar.',
                'codigo' => 'termos_pendentes',
            ]);
        // Vinda de um dos `require` da etapa 2.
        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)
            ->assertStatus(409)
            ->assertExactJson([
                'mensagem' => 'Aceite a versão nova dos termos para continuar.',
                'codigo' => 'termos_pendentes',
            ]);
        // Gravação também: o porteiro vem antes de qualquer efeito.
        $this->comoSite($cookie)->postJson('/api/compras', ['fazenda_id' => $this->fazenda])
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'termos_pendentes');
    }

    public function test_as_rotas_livres_passam_sem_aceite(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)->getJson('/api/auth/eu')->assertOk();
        $this->comoSite($cookie)->getJson('/api/termos')->assertOk();
        $this->comoSite($cookie)->getJson('/api/conta')->assertOk();
        $this->comoSite($cookie)->putJson('/api/conta/nome', ['nome' => 'Ana Lima Ribeiro'])->assertOk();
        $this->comoSite($cookie)->postJson('/api/conta/sair-dos-outros-aparelhos')->assertOk();
        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();
    }

    public function test_sair_passa_sem_aceite(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)->postJson('/api/auth/logout')->assertOk();
    }

    public function test_depois_do_aceite_a_operacao_passa(): void
    {
        $cookie = $this->entrar();
        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)->assertStatus(409);

        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();

        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)->assertOk();
        $this->comoSite($cookie)->getJson('/api/compras?fazenda_id='.$this->fazenda)->assertOk();
    }

    public function test_mudar_a_versao_na_configuracao_pede_o_aceite_de_novo(): void
    {
        $cookie = $this->entrar();
        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();
        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)->assertOk();

        config(['bovino.termos.versao' => '2027-03-versao-nova']);

        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)
            ->assertStatus(409)
            ->assertJsonPath('codigo', 'termos_pendentes');
        $this->comoSite($cookie)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('termos_pendentes', true);
        // O aceite antigo continua guardado: a prova de que a pessoa aceitou a versão de então.
        $this->assertSame(1, DB::table('aceites_termos')->where('usuario_id', $this->ana->id)->count());
    }

    public function test_sessao_aberta_antes_do_deploy_tambem_e_barrada(): void
    {
        // A sessão nasce sem nenhum aceite gravado: é o estado de quem entrou antes da etapa.
        $cookie = $this->entrar();
        $this->assertSame(0, DB::table('aceites_termos')->count());

        $this->comoSite($cookie)->getJson('/api/painel?fazenda_id='.$this->fazenda)->assertStatus(409);
    }

    public function test_acting_as_nao_passa_pelo_porteiro(): void
    {
        // O porteiro vale só para requisição do site: o teste por `actingAs` (e a chave de acesso) não o encontra.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->ana, ['*']);

        $this->assertSame(0, DB::table('aceites_termos')->count());
        $this->getJson('/api/painel?fazenda_id='.$this->fazenda)->assertOk();
        $this->getJson('/api/compras?fazenda_id='.$this->fazenda)->assertOk();
    }

    public function test_eu_traz_termos_pendentes(): void
    {
        $cookie = $this->entrar();

        $this->comoSite($cookie)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('termos_pendentes', true);

        $this->comoSite($cookie)->postJson('/api/termos/aceitar', ['versao' => $this->versao()])->assertOk();

        $this->comoSite($cookie)->getJson('/api/auth/eu')->assertOk()
            ->assertJsonPath('termos_pendentes', false)
            ->assertJsonPath('usuario.nome', 'Ana Ribeiro');
    }

    public function test_eu_por_acting_as_tambem_traz_termos_pendentes(): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->ana, ['*']);
        $this->getJson('/api/auth/eu')->assertOk()->assertJsonPath('termos_pendentes', true);

        $this->gravarAceite($this->ana, $this->versao());
        $this->getJson('/api/auth/eu')->assertOk()->assertJsonPath('termos_pendentes', false);
    }

    public function test_aceite_de_versao_antiga_nao_zera_a_pendencia(): void
    {
        $this->gravarAceite($this->ana, '2025-01-antiga');
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->ana, ['*']);

        $this->getJson('/api/auth/eu')->assertOk()->assertJsonPath('termos_pendentes', true);
    }
}
