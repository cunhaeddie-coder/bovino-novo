<?php

namespace Tests\Feature\Jornadas\Apoio;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\Convite;
use App\Models\Usuario;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * Monta o elenco das jornadas do banco vazio só pelos caminhos de uso (DA14): cadastro, link do
 * e-mail, login e criação da fazenda com o CPF (todos por rota HTTP, com a sessão em cookie que o
 * login do site abre). Nenhuma linha é inserida direto no banco. Dados fictícios.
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

    /**
     * O produtor nasce pelo caminho de uso: se cadastra (a conta aceita os termos, DA9), abre o link do e-mail
     * (lido pelo Mail::fake), entra pelo login do site e cria a fazenda com o CPF pela rota (DA10).
     */
    protected function elencoDoProdutor(string $nome, string $email, string $fazenda, string $estado, string $documentoDoTitular, string $genero = 'feminino'): void
    {
        $this->prepararSite();
        Mail::fake();

        $this->chamar('POST', '/api/auth/registrar', [
            'nome' => $nome, 'genero' => $genero, 'email' => $email, 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertStatus(202);

        $enviados = Mail::sent(ConfirmeSeuEmail::class, fn (ConfirmeSeuEmail $mail) => $mail->hasTo($email));
        Assert::assertCount(1, $enviados, "o cadastro de {$email} deve mandar 1 e-mail de confirmação");
        $link = (string) $enviados->first()->link;
        Assert::assertStringContainsString('#t=', $link);
        $this->chamar('POST', '/api/auth/confirmar-email', ['token' => substr($link, strpos($link, '#t=') + 3)])->assertOk();

        $this->donoId = Usuario::where('email', $email)->value('id');
        $this->entrar($email);

        $criada = $this->chamar('POST', '/api/fazendas', [
            'nome' => $fazenda, 'estado' => $estado, 'documento' => $documentoDoTitular,
            'chave_idempotencia' => 'elenco-'.sha1($email),
        ])->assertCreated();
        $this->fazendaId = (int) $criada->json('fazenda.id');
    }

    /**
     * A dona (a sessão aberta) convida alguém pelo e-mail; a pessoa aceita criando a senha e a sessão passa a ser a dela. O que o
     * convite e o aceite gravam não é conferido aqui (a J3a faz isso): o ajudante só monta o elenco, só por rotas.
     * Devolve o id do novo usuário; a sessão da dona deve ser guardada antes (`sessaoAtual`) para voltar a ela.
     */
    protected function convidarEAceitar(int $fazendaId, string $nome, string $email, string $papel, string $genero = 'masculino'): int
    {
        $this->chamar('POST', "/api/fazendas/{$fazendaId}/convites", [
            'nome' => $nome, 'email' => $email, 'papel' => $papel, 'chave_idempotencia' => 'elenco-convite-'.sha1($email),
        ])->assertCreated();
        $token = $this->tokenDoEmail(Convite::class, $email);
        $this->usarSessao([]);
        $aceite = $this->chamar('POST', '/api/convites/aceitar-criando-conta', [
            'token' => $token, 'nome' => $nome, 'genero' => $genero, 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertCreated();
        $this->usarSessao($this->sessaoDe($aceite));

        return (int) Usuario::where('email', $email)->value('id');
    }

    protected function entrar(string $email, string $senha = self::SENHA): void
    {
        $this->cookies = [];
        $resposta = $this->chamar('POST', '/api/auth/login', ['identificador' => $email, 'senha' => $senha])->assertOk();
        $this->cookies = $this->sessaoDe($resposta);
    }

    /** O cookie de sessão que uma resposta abriu (o login e o "aceitar criando a conta"). @return array<string,string> */
    protected function sessaoDe(TestResponse $resposta): array
    {
        $nome = config('session.cookie');
        $cookie = $resposta->getCookie($nome, false);
        Assert::assertNotNull($cookie, 'a resposta deve abrir a sessão em cookie');

        return [$nome => CookieValuePrefix::remove(app('encrypter')->decrypt($cookie->getValue(), false))];
    }

    /** O cookie da sessão em uso: guardar para voltar a ela depois (cada aparelho tem o seu). @return array<string,string> */
    protected function sessaoAtual(): array
    {
        return $this->cookies;
    }

    /** @param  array<string,string>  $sessao */
    protected function usarSessao(array $sessao): void
    {
        $this->cookies = $sessao;
    }

    /**
     * O token (depois de "#t=") do último e-mail da classe mandado a esse endereço, lido do Mail::fake.
     *
     * @param  class-string  $classe
     */
    protected function tokenDoEmail(string $classe, string $destino): string
    {
        $enviados = Mail::sent($classe, fn ($mail) => $mail->hasTo($destino));
        Assert::assertNotEmpty($enviados->all(), "esperava um e-mail {$classe} para {$destino}");
        $link = (string) $enviados->last()->link;
        Assert::assertStringContainsString('#t=', $link);

        return substr($link, strpos($link, '#t=') + 3);
    }

    /** Cada requisição real tem o seu próprio container: zera o que o Store e o guard guardam em memória. */
    protected function chamar(string $metodo, string $uri, array $corpo = []): TestResponse
    {
        return $this->sessaoDaChamada()->json($metodo, $uri, $corpo);
    }

    /**
     * A chamada com arquivos (o envio da tela de campo, com as fotos): multipart, com a mesma sessão e o mesmo cookie do `chamar`. Os
     * arquivos entram no corpo como `UploadedFile::fake()`.
     */
    protected function chamarComArquivos(string $uri, array $corpo): TestResponse
    {
        return $this->sessaoDaChamada()->withHeader('Accept', 'application/json')->post($uri, $corpo);
    }

    private function sessaoDaChamada(): static
    {
        if (config('session.driver') === 'database') {
            // Sessão em banco (DA18): cada requisição real tem o próprio container e o driver relê o banco.
            app('auth')->forgetGuards();
            app()->forgetInstance('auth.driver');
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
        } else {
            app('session.store')->flush();
            app('auth')->forgetGuards();
        }

        // O `withCookie` do Laravel acumula no teste: sem zerar, a sessão anterior voltaria numa chamada sem login.
        $this->defaultCookies = [];
        $teste = $this->withCredentials()->withHeaders(['Origin' => self::SITE, 'Referer' => self::SITE.'/']);
        foreach ($this->cookies as $nome => $valor) {
            $teste = $teste->withCookie($nome, $valor);
        }

        return $teste;
    }

    /**
     * O cadastro "Sou motorista" (DE15): a pessoa se cadastra como qualquer conta, confirma o e-mail pelo link, entra e manda os dados do
     * motorista. O cadastro nasce pendente; quem aprova é a equipe Bovino, pelo comando (`aprovarMotoristaPeloComando`). A sessão fica a dele.
     *
     * @param  array<string,string>  $dados  documento, cnh, placa, telefone, cidade e uf
     */
    protected function cadastrarMotorista(string $nome, string $email, array $dados, string $genero = 'masculino'): void
    {
        $this->usarSessao([]);
        $this->chamar('POST', '/api/auth/registrar', [
            'nome' => $nome, 'genero' => $genero, 'email' => $email, 'senha' => self::SENHA, 'senha_confirmacao' => self::SENHA,
            'termos_versao' => config('bovino.termos.versao'),
        ])->assertStatus(202);
        $this->chamar('POST', '/api/auth/confirmar-email', ['token' => $this->tokenDoEmail(ConfirmeSeuEmail::class, $email)])->assertOk();
        $this->entrar($email);
        $this->chamar('POST', '/api/motorista/cadastro', $dados)->assertCreated();
    }

    /** A aprovação da equipe Bovino: o comando de socorro da agência (`motoristas:aprovar`), que avisa o motorista por e-mail. */
    protected function aprovarMotoristaPeloComando(string $email): void
    {
        Assert::assertSame(0, Artisan::call('motoristas:aprovar', ['email' => $email]), Artisan::output());
    }

    /** O id da sessão de pesagem mais nova (a que o passo acabou de gravar). */
    protected function ultimaSessaoDePesagem(): int
    {
        return (int) DB::table('sessoes_pesagem')->max('id');
    }

    /**
     * O desfazer de um registro pela rota `/api/{recurso}/{id}/desfazer` (a da pesagem, da compra, do evento de saúde…), com a chave do pedido
     * e, se houver, o motivo. Devolve a resposta: quem chama diz se é 201, 200 (reenvio) ou 422 (recusa).
     */
    protected function desfazer(string $recurso, int $id, string $chave, ?string $motivo = null): TestResponse
    {
        return $this->acao("/api/{$recurso}/{$id}/desfazer", ['chave_idempotencia' => $chave] + ($motivo === null ? [] : ['motivo' => $motivo]));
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

    /** O worker de minuto em minuto até a fila esvaziar: cada rodada leva no máximo 50 eventos (OutboxService), e a J4 tem mais que isso. */
    protected function processarTodosOsEventos(): void
    {
        for ($rodada = 0; $rodada < 20; $rodada++) {
            $this->processarEventos();
            if (DB::table('eventos_dominio')->where('status_consequencia', 'pendente')->doesntExist()) {
                return;
            }
        }
        Assert::fail('a fila de eventos não esvaziou em 20 rodadas do worker');
    }
}
