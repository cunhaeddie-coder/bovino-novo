<?php

namespace Tests\Feature\VerticalConta;

use App\Models\EventoConta;
use App\Models\Usuario;
use App\Support\Aparelho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * Minha conta com o driver de sessão `database` e entradas de verdade pelo site (DA6): sair dos outros aparelhos,
 * trocar a senha derrubando as outras sessões e a lista de aparelhos sem o id da sessão.
 */
class MinhaContaSessoesTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    private const FIREFOX_LINUX = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';

    private Usuario $ana;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'session.driver' => 'database',
            'sanctum.stateful' => ['homolog.bovino.agr.br'],
            'cors.allowed_origins' => [self::SITE],
        ]);
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
    }

    public function test_trocar_a_senha_derruba_as_outras_sessoes_e_a_atual_continua(): void
    {
        $atual = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $outra = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $terceira = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $daBia = $this->entrarPeloSite('bia.campos@exemplo.test', 'senha-da-bia-9');
        $this->assertSame(3, DB::table('sessions')->where('user_id', $this->ana->id)->count());

        $this->comoSite($atual)->postJson('/api/conta/senha', [
            'senha_atual' => 'senha-antiga-1', 'senha_nova' => 'Capim-Santo-47', 'senha_nova_confirmacao' => 'Capim-Santo-47',
        ])->assertOk();

        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->ana->id)->count());
        $this->assertSame(array_values($atual)[0], DB::table('sessions')->where('user_id', $this->ana->id)->value('id'));
        $this->comoSite($atual)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('usuario.nome', 'Ana Ribeiro');
        $this->comoSite($outra)->getJson('/api/auth/eu')->assertStatus(401);
        $this->comoSite($terceira)->getJson('/api/auth/eu')->assertStatus(401);
        $this->comoSite($daBia)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('usuario.nome', 'Bia Campos');
    }

    public function test_sair_dos_outros_aparelhos_conta_sessoes_e_chaves(): void
    {
        $atual = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $outra = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $terceira = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $this->ana->createToken('celular antigo');
        $daBia = $this->entrarPeloSite('bia.campos@exemplo.test', 'senha-da-bia-9');

        $this->comoSite($atual)->postJson('/api/conta/sair-dos-outros-aparelhos')
            ->assertOk()
            ->assertJsonPath('sessoes_encerradas', 3);

        $this->comoSite($atual)->getJson('/api/auth/eu')->assertOk();
        $this->comoSite($outra)->getJson('/api/auth/eu')->assertStatus(401);
        $this->comoSite($terceira)->getJson('/api/auth/eu')->assertStatus(401);
        $this->comoSite($daBia)->getJson('/api/auth/eu')->assertOk();
        $this->assertSame(0, $this->ana->tokens()->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->ana->id)->count());
        $this->assertSame(['quantos' => 3], EventoConta::where('tipo', 'sessoes_encerradas')->sole()->dados);
    }

    public function test_a_lista_de_aparelhos_mostra_navegador_sistema_e_ultimo_uso_sem_o_id_da_sessao(): void
    {
        $chrome = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1', self::CHROME_WINDOWS);
        $safari = $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1', self::SAFARI_IPHONE);
        $this->entrarPeloSite('bia.campos@exemplo.test', 'senha-da-bia-9', self::FIREFOX_LINUX);

        $resposta = $this->comoSite($chrome)->withHeader('User-Agent', self::CHROME_WINDOWS)->getJson('/api/conta')->assertOk();

        $aparelhos = collect($resposta->json('aparelhos'));
        $this->assertCount(2, $aparelhos, 'só os aparelhos da própria conta');
        $este = $aparelhos->firstWhere('este_aparelho', true);
        $this->assertSame(['Chrome', 'Windows'], [$este['navegador'], $este['sistema']]);
        $outro = $aparelhos->firstWhere('este_aparelho', false);
        $this->assertSame(['Safari', 'iPhone'], [$outro['navegador'], $outro['sistema']]);
        foreach ($aparelhos as $aparelho) {
            $this->assertEqualsCanonicalizing(['navegador', 'sistema', 'ultimo_uso', 'este_aparelho'], array_keys($aparelho));
            $this->assertNotEmpty($aparelho['ultimo_uso']);
        }

        // O id da sessão é o valor do cookie: nunca sai na resposta.
        $corpo = (string) $resposta->getContent();
        $this->assertStringNotContainsString(array_values($chrome)[0], $corpo);
        $this->assertStringNotContainsString(array_values($safari)[0], $corpo);
        $this->assertStringNotContainsString('127.0.0.1', $corpo, 'sem endereço (P9)');
        $this->assertStringNotContainsString('ip_address', $corpo);
    }

    public function test_com_outro_driver_de_sessao_a_lista_de_aparelhos_fica_vazia(): void
    {
        $this->entrarPeloSite('ana.ribeiro@exemplo.test', 'senha-antiga-1');
        config(['session.driver' => 'array']);
        app('session')->forgetDrivers();

        $this->actingAs($this->ana, 'sanctum')->getJson('/api/conta')->assertOk()->assertJsonPath('aparelhos', []);
    }

    /** @return array<string, array{0: ?string, 1: string, 2: string}> */
    public static function agentes(): array
    {
        return [
            'Edge no Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'Edge', 'Windows'],
            'Chrome no Android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome', 'Android'],
            'Samsung Internet' => ['Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36', 'Samsung Internet', 'Android'],
            'Firefox no Linux' => [self::FIREFOX_LINUX, 'Firefox', 'Linux'],
            'Safari no Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15', 'Safari', 'Mac'],
            'Safari no iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari', 'iPad'],
            'Safari no iPhone' => [self::SAFARI_IPHONE, 'Safari', 'iPhone'],
            'Chrome no iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome', 'iPhone'],
            'Firefox no Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', 'Firefox', 'Windows'],
            'desconhecido' => ['curl/8.5.0', 'Navegador desconhecido', 'Sistema desconhecido'],
            'vazio' => ['', 'Navegador desconhecido', 'Sistema desconhecido'],
            'sem agente' => [null, 'Navegador desconhecido', 'Sistema desconhecido'],
        ];
    }

    #[DataProvider('agentes')]
    public function test_o_aparelho_sai_do_agente_do_navegador(?string $agente, string $navegador, string $sistema): void
    {
        $this->assertSame(['navegador' => $navegador, 'sistema' => $sistema], Aparelho::de($agente));
    }
}
