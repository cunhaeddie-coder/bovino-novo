<?php

namespace Tests\Feature\Jornadas\Apoio;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\MailFake;
use PHPUnit\Framework\Assert;

/**
 * Ajudante "ação → efeitos" (DA14, molde do CED Gestão): mede o banco inteiro antes e depois
 * de um passo e confere que nasceu exatamente o que a regra diz, nem mais, nem menos. Conta as
 * linhas de TODAS as tabelas (efeito a mais em qualquer módulo aparece) e lista os eventos novos
 * de `eventos_dominio` na ordem em que foram gravados (todo efeito vira evento). A própria
 * `eventos_dominio` fica fora da contagem de linhas: ela é conferida pela lista de eventos.
 * O mesmo vale para `eventos_conta` (o histórico da conta, DA18): conferida pela lista dos tipos
 * novos. Com o `Mail::fake()` ligado, lista também os e-mails enviados no passo ("Classe > destinatário",
 * em ordem alfabética); sem o fake, a lista fica vazia. Com `Efeitos::guardandoArquivosEm('campo')` (depois do `Storage::fake`), lista também os
 * arquivos novos guardados nos discos pedidos no passo ("disco:caminho", em ordem alfabética), para a foto que o passo grava (E4-A8.01).
 */
final class Efeitos
{
    /** Tabelas da infraestrutura do framework: não são efeito de ação de uso. */
    private const FORA = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    /** @var list<string> os discos (`Storage::fake`) de que o passo lista os arquivos novos */
    private static array $discos = [];

    /** Liga a lista dos arquivos novos dos discos (já com `Storage::fake`); chamar `semArquivos()` ao fim do teste. */
    public static function guardandoArquivosEm(string ...$discos): void
    {
        self::$discos = array_values($discos);
    }

    public static function semArquivos(): void
    {
        self::$discos = [];
    }

    /**
     * @param  array<string,int>  $linhas  tabela => quantas linhas a mais (ou a menos)
     * @param  list<string>  $eventos  tipos dos eventos novos, na ordem em que foram gravados
     * @param  list<string>  $eventosConta  tipos dos eventos novos da conta, na ordem em que foram gravados
     * @param  list<string>|null  $emails  "Classe > destinatário" dos e-mails enviados no passo
     * @param  list<string>|null  $arquivos  "disco:caminho" dos arquivos novos; nulo quando o teste não guarda arquivos
     */
    private function __construct(
        public readonly array $linhas,
        public readonly array $eventos,
        public readonly mixed $retorno,
        public readonly array $eventosConta = [],
        public readonly array $emails = [],
        public readonly ?array $arquivos = null,
    ) {}

    public static function de(Closure $acao): self
    {
        $antes = self::contagens();
        $ultimoEvento = (int) DB::table('eventos_dominio')->max('id');
        $ultimoEventoConta = (int) DB::table('eventos_conta')->max('id');
        $emailsAntes = self::emailsEnviados();
        $arquivosAntes = self::$discos === [] ? null : self::arquivosGuardados();

        $retorno = $acao();

        $depois = self::contagens();
        $linhas = [];
        foreach ($depois as $tabela => $quantas) {
            $diferenca = $quantas - ($antes[$tabela] ?? 0);
            if ($diferenca !== 0) {
                $linhas[$tabela] = $diferenca;
            }
        }
        ksort($linhas);
        $eventos = DB::table('eventos_dominio')->where('id', '>', $ultimoEvento)->orderBy('id')->pluck('tipo')->all();

        $eventosConta = DB::table('eventos_conta')->where('id', '>', $ultimoEventoConta)->orderBy('id')->pluck('tipo')->all();
        $emails = self::emailsEnviados();
        foreach ($emailsAntes as $enviado) {
            unset($emails[array_search($enviado, $emails, true)]);
        }
        $emails = array_values($emails);

        $arquivos = $arquivosAntes === null ? null : array_values(array_diff(self::arquivosGuardados(), $arquivosAntes));

        return new self($linhas, $eventos, $retorno, $eventosConta, $emails, $arquivos);
    }

    /**
     * @param  array<string,int>  $linhas
     * @param  list<string>  $eventos
     * @param  list<string>  $eventosConta  sem a lista, o passo não pode ter gravado evento da conta
     * @param  list<string>|null  $emails  "Classe > destinatário" (a classe sem o namespace), em ordem alfabética
     * @param  list<string>|null  $arquivos  "disco:caminho" dos arquivos novos, em ordem alfabética; nulo = o passo não confere (com a lista ligada, o `nadaNovo` exige vazia)
     */
    public function exatamente(array $linhas, array $eventos, string $passo, array $eventosConta = [], ?array $emails = null, ?array $arquivos = null): self
    {
        ksort($linhas);
        Assert::assertSame($linhas, $this->linhas, "{$passo}: linhas novas no banco diferentes do esperado");
        Assert::assertSame($eventos, $this->eventos, "{$passo}: eventos de domínio diferentes do esperado");
        // Sem a lista, nenhum evento da conta: a mesma prova de quando `eventos_conta` entrava na contagem de linhas
        // (revisão R4 do #112). Os e-mails, `null` = o passo não confere (as suítes antigas nunca conferiram).
        Assert::assertSame($eventosConta, $this->eventosConta, "{$passo}: eventos da conta diferentes do esperado");
        if ($emails !== null) {
            Assert::assertSame($emails, $this->emails, "{$passo}: e-mails enviados diferentes do esperado");
        }
        if ($arquivos !== null) {
            Assert::assertSame($arquivos, $this->arquivos, "{$passo}: arquivos guardados diferentes do esperado");
        }

        return $this;
    }

    /** Recusa e reenvio: a ação não deixou rastro nenhum (nem evento). */
    public function nadaNovo(string $passo): self
    {
        return $this->exatamente([], [], $passo, [], [], $this->arquivos === null ? null : []);
    }

    /**
     * Todos os e-mails enviados desde o `Mail::fake()`, na ordem do envio (as classes de `app/Mail`).
     *
     * @return list<string>
     */
    private static function emailsEnviados(): array
    {
        $fake = Mail::getFacadeRoot();
        if (! $fake instanceof MailFake) {
            return [];
        }

        $lista = [];
        foreach (glob(app_path('Mail/*.php')) ?: [] as $arquivo) {
            $classe = 'App\\Mail\\'.basename($arquivo, '.php');
            // A base dos e-mails da conta casaria com as filhas: só as classes finais entram.
            if ((new \ReflectionClass($classe))->isAbstract() || $classe === 'App\\Mail\\EmailDaConta') {
                continue;
            }
            foreach ($fake->sent($classe) as $mail) {
                foreach ($mail->to as $destino) {
                    $lista[] = class_basename($classe).' > '.$destino['address'];
                }
            }
        }

        // O fake guarda a ordem só dentro de cada classe: a lista sai ordenada pelo nome.
        sort($lista);

        return $lista;
    }

    /**
     * Todos os arquivos dos discos ligados, "disco:caminho", em ordem alfabética.
     *
     * @return list<string>
     */
    private static function arquivosGuardados(): array
    {
        $lista = [];
        foreach (self::$discos as $disco) {
            foreach (Storage::disk($disco)->allFiles() as $caminho) {
                $lista[] = "{$disco}:{$caminho}";
            }
        }
        sort($lista);

        return $lista;
    }

    /** @return array<string,int> */
    private static function contagens(): array
    {
        $contagens = [];
        // No MySQL, sem o nome do banco, a lista traz as tabelas de todos os bancos do servidor.
        $tabelas = DB::getDriverName() === 'sqlite' ? Schema::getTables() : Schema::getTables(DB::getDatabaseName());
        foreach (array_column($tabelas, 'name') as $tabela) {
            if (! in_array($tabela, self::FORA, true) && ! in_array($tabela, ['eventos_dominio', 'eventos_conta'], true)) {
                $contagens[$tabela] = DB::table($tabela)->count();
            }
        }

        return $contagens;
    }
}
