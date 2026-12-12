<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Http\Middleware\LimiteAtomico;
use App\Services\AuthService;
use App\Services\TravaDeEntrada;
use App\Support\ContagemAtomica;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Feature\VerticalAutenticacao\Apoio\ArmazemQueFalhaNoIncremento;
use Tests\Feature\VerticalAutenticacao\Apoio\ArmazemQueIntercala;
use Tests\TestCase;

/**
 * DA5b (T06b): a contagem da trava e dos limites do `throttle` é atômica, mesmo com outro processo
 * somando no meio. O `ArmazemQueIntercala` faz essa soma alheia num ponto escolhido.
 */
class ContagemAtomicaTest extends TestCase
{
    use RefreshDatabase;

    private ArmazemQueIntercala $armazem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armazem = new ArmazemQueIntercala;
        Cache::store()->setStore($this->armazem);
    }

    private function entrar(string $email, string $senha = 'errada')
    {
        return $this->withHeader('Origin', 'https://homolog.bovino.agr.br')
            ->postJson('/api/auth/login', ['identificador' => $email, 'senha' => $senha]);
    }

    private function criarConta(string $email)
    {
        return $this->withHeader('Origin', 'https://homolog.bovino.agr.br')
            ->postJson('/api/auth/registrar', ['nome' => 'Fulano', 'genero' => 'masculino', 'email' => $email, 'senha' => 'Capim-Santo-47', 'senha_confirmacao' => 'Capim-Santo-47', 'termos_versao' => config('bovino.termos.versao')]);
    }

    public function test_soma_alheia_na_abertura_da_janela_nao_se_perde(): void
    {
        $this->armazem->put('chave-teste', 0, 60);
        $this->armazem->armar('chave-teste', ArmazemQueIntercala::DEPOIS_DO_INCREMENTO);

        RateLimiter::increment('chave-teste', 60);

        $this->assertSame(2, (int) RateLimiter::attempts('chave-teste'));
    }

    public function test_soma_alheia_na_abertura_da_janela_nao_se_perde_na_trava(): void
    {
        $chave = 'trava-entrada:'.sha1('jose@fazenda.com');
        $this->armazem->put($chave, 0, 900);
        $this->armazem->armar($chave, ArmazemQueIntercala::DEPOIS_DO_INCREMENTO);

        app(TravaDeEntrada::class)->reservar('jose@fazenda.com');

        $this->assertSame(2, (int) RateLimiter::attempts($chave));
    }

    public function test_limite_da_rota_conta_antes_de_conferir(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        for ($i = 0; $i < 4; $i++) {
            $this->entrar('jose@fazenda.com')->assertStatus(422);
        }

        $this->armazem->armar(md5('entrar'.'jose@fazenda.com|127.0.0.1'), ArmazemQueIntercala::DEPOIS_DA_LEITURA);

        $this->entrar('jose@fazenda.com')->assertStatus(429);
    }

    public function test_se_o_incremento_falha_uma_vez_repete_e_a_contagem_segue(): void
    {
        $armazem = new ArmazemQueFalhaNoIncremento('chave-que-vence', 1);
        Cache::store()->setStore($armazem);

        $this->assertSame(1, RateLimiter::increment('chave-que-vence', 60));
        $this->assertSame(2, $armazem->chamadas, 'repetiu uma vez');
        $this->assertSame(2, RateLimiter::increment('chave-que-vence', 60), 'a contagem seguiu de onde parou');
    }

    public function test_se_o_incremento_falha_duas_vezes_conta_como_acima_de_qualquer_limite(): void
    {
        $armazem = new ArmazemQueFalhaNoIncremento('chave-que-vence', 2);
        Cache::store()->setStore($armazem);

        $this->assertSame(PHP_INT_MAX, RateLimiter::increment('chave-que-vence', 60));
        $this->assertSame(2, $armazem->chamadas, 'repetiu uma vez só, sem laço');
    }

    public function test_a_trava_de_entrada_falha_fechada_quando_o_incremento_falha_duas_vezes(): void
    {
        $chave = 'trava-entrada:'.sha1('jose@fazenda.com');
        Cache::store()->setStore(new ArmazemQueFalhaNoIncremento($chave, 2));

        try {
            app(TravaDeEntrada::class)->reservar('jose@fazenda.com');
            $this->fail('a trava devia recusar quando a contagem falha duas vezes');
        } catch (HttpResponseException $e) {
            $this->assertSame(429, $e->getResponse()->getStatusCode());
        }
    }

    public function test_limite_da_rota_recusa_com_429_quando_o_incremento_falha_duas_vezes(): void
    {
        app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Cache::store()->setStore(new ArmazemQueFalhaNoIncremento(md5('entrar'.'jose@fazenda.com|127.0.0.1'), 2));

        $this->entrar('jose@fazenda.com', 'senha123')->assertStatus(429);
    }

    public function test_devolver_sem_contagem_nao_deixa_saldo(): void
    {
        $trava = app(TravaDeEntrada::class);
        $trava->reservar('jose@fazenda.com');
        $trava->limpar('jose@fazenda.com');
        $trava->devolver('jose@fazenda.com');

        $this->assertSame(0, (int) RateLimiter::attempts('trava-entrada:'.sha1('jose@fazenda.com')));
    }

    public function test_recusa_por_um_limite_nao_gasta_o_outro(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->criarConta('a@fazenda.com');
        }
        $this->criarConta('a@fazenda.com')->assertStatus(429);

        $this->criarConta('b@fazenda.com')->assertStatus(202);
        $this->criarConta('c@fazenda.com')->assertStatus(202);
        $this->criarConta('d@fazenda.com')->assertStatus(429);
    }

    public function test_ligacao_do_container_do_apelido_e_do_cache(): void
    {
        $this->assertInstanceOf(ContagemAtomica::class, app(\Illuminate\Cache\RateLimiter::class));
        $this->assertInstanceOf(ContagemAtomica::class, RateLimiter::getFacadeRoot());
        $this->assertSame(LimiteAtomico::class, app('router')->getMiddleware()['throttle']);

        $this->expectException(LogicException::class);
        new ContagemAtomica(new Repository(new NullStore));
    }

    public function test_limit_after_e_recusado(): void
    {
        RateLimiter::for('depois', fn () => Limit::perMinute(5)->after(fn () => true));
        Route::get('/api/teste-depois', fn () => 'ok')->middleware('throttle:depois');

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->get('/api/teste-depois');
    }
}
