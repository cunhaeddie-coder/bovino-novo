<?php

namespace Tests\Feature\Jornadas\Apoio;

use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\TitularService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * Monta o elenco das jornadas do banco vazio só pelos caminhos de uso (DA14): o usuário nasce
 * pelo AuthService (o mesmo de POST /api/auth/registrar), a fazenda pelo comando
 * `fazenda:criar`, o titular pelo TitularService (não há rota; é o passo da Carteira) e daí em
 * diante só rotas HTTP, com a sessão em cookie que o login do site abre. Nenhuma linha é
 * inserida direto no banco. Dados fictícios.
 */
trait MontaElenco
{
    protected const SITE = 'https://homolog.bovino.agr.br';

    protected const SENHA = 'senha-da-jornada';

    /** @var array<string,string> */
    private array $cookies = [];

    protected int $fazendaId = 0;

    protected int $donoId = 0;

    protected function prepararSite(): void
    {
        config(['sanctum.stateful' => ['homolog.bovino.agr.br'], 'cors.allowed_origins' => [self::SITE]]);
    }

    /** O produtor se cadastra (pela rota), a fazenda nasce pelo comando e ele entra pelo login do site. */
    protected function elencoDoProdutor(string $nome, string $email, string $fazenda, string $estado, string $documentoDoTitular): void
    {
        $this->prepararSite();
        $this->chamar('POST', '/api/auth/registrar', ['nome' => $nome, 'email' => $email, 'senha' => self::SENHA])->assertCreated();

        Assert::assertSame(0, Artisan::call('fazenda:criar', ['identificador' => $email, 'nome' => $fazenda, '--estado' => $estado]));
        $this->fazendaId = Fazenda::where('nome', $fazenda)->value('id');
        $this->donoId = Usuario::where('email', $email)->value('id');

        app(TitularService::class)->vincular($this->donoId, $this->fazendaId, $documentoDoTitular, 'cpf');

        $this->entrar($email);
    }

    protected function entrar(string $email): void
    {
        $this->cookies = [];
        $resposta = $this->chamar('POST', '/api/auth/login', ['identificador' => $email, 'senha' => self::SENHA])->assertOk();
        $nome = config('session.cookie');
        $cookie = $resposta->getCookie($nome, false);
        Assert::assertNotNull($cookie, 'o login do site deve abrir a sessão em cookie');
        $this->cookies = [$nome => CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false))];
    }

    /** Cada requisição real tem o seu próprio container: zera o que o Store e o guard guardam em memória. */
    protected function chamar(string $metodo, string $uri, array $corpo = []): TestResponse
    {
        app('session.store')->flush();
        app('auth')->forgetGuards();

        $teste = $this->withCredentials()->withHeaders(['Origin' => self::SITE, 'Referer' => self::SITE.'/']);
        foreach ($this->cookies as $nome => $valor) {
            $teste = $teste->withCookie($nome, $valor);
        }

        return $teste->json($metodo, $uri, $corpo);
    }

    /** POST de uma ação da fazenda (o corpo já leva fazenda_id). */
    protected function acao(string $uri, array $corpo): TestResponse
    {
        return $this->chamar('POST', $uri, array_merge(['fazenda_id' => $this->fazendaId], $corpo));
    }

    protected function ler(string $uri, array $consulta = []): TestResponse
    {
        return $this->chamar('GET', $uri.'?'.http_build_query(array_merge(['fazenda_id' => $this->fazendaId], $consulta)));
    }

    /** O worker que roda de minuto em minuto na homologação: processa os eventos pendentes (outbox). */
    protected function processarEventos(): void
    {
        Assert::assertSame(0, Artisan::call('eventos:processar'));
    }
}
