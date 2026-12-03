<?php

namespace Tests\Feature\Jornadas\Apoio;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Assert;

/**
 * Ajudante "ação → efeitos" (DA14, molde do CED Gestão): mede o banco inteiro antes e depois
 * de um passo e confere que nasceu exatamente o que a regra diz, nem mais, nem menos. Conta as
 * linhas de TODAS as tabelas (efeito a mais em qualquer módulo aparece) e lista os eventos novos
 * de `eventos_dominio` na ordem em que foram gravados (todo efeito vira evento). A própria
 * `eventos_dominio` fica fora da contagem de linhas: ela é conferida pela lista de eventos.
 */
final class Efeitos
{
    /** Tabelas da infraestrutura do framework: não são efeito de ação de uso. */
    private const FORA = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    /**
     * @param  array<string,int>  $linhas  tabela => quantas linhas a mais (ou a menos)
     * @param  list<string>  $eventos  tipos dos eventos novos, na ordem em que foram gravados
     */
    private function __construct(public readonly array $linhas, public readonly array $eventos, public readonly mixed $retorno) {}

    public static function de(Closure $acao): self
    {
        $antes = self::contagens();
        $ultimoEvento = (int) DB::table('eventos_dominio')->max('id');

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

        return new self($linhas, $eventos, $retorno);
    }

    /**
     * @param  array<string,int>  $linhas
     * @param  list<string>  $eventos
     */
    public function exatamente(array $linhas, array $eventos, string $passo): self
    {
        ksort($linhas);
        Assert::assertSame($linhas, $this->linhas, "{$passo}: linhas novas no banco diferentes do esperado");
        Assert::assertSame($eventos, $this->eventos, "{$passo}: eventos de domínio diferentes do esperado");

        return $this;
    }

    /** Recusa e reenvio: a ação não deixou rastro nenhum (nem evento). */
    public function nadaNovo(string $passo): self
    {
        return $this->exatamente([], [], $passo);
    }

    /** @return array<string,int> */
    private static function contagens(): array
    {
        $contagens = [];
        // No MySQL, sem o nome do banco, a lista traz as tabelas de todos os bancos do servidor.
        $tabelas = DB::getDriverName() === 'sqlite' ? Schema::getTables() : Schema::getTables(DB::getDatabaseName());
        foreach (array_column($tabelas, 'name') as $tabela) {
            if (! in_array($tabela, self::FORA, true) && $tabela !== 'eventos_dominio') {
                $contagens[$tabela] = DB::table($tabela)->count();
            }
        }

        return $contagens;
    }
}
