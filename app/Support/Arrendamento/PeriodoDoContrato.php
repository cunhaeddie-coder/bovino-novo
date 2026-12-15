<?php

namespace App\Support\Arrendamento;

use Carbon\CarbonImmutable;
use DomainException;

/**
 * PA4 (pacote 3 da etapa 4): a única classe que conta as parcelas e os vencimentos do contrato de
 * arrendamento. Pura, sem banco e sem "hoje": quem chama passa o dia. As frases de recusa são as da
 * FA1 (conversa-lacunas-pacote3-arrendamento), aprovadas pelo produtor.
 *
 *  - N: o inteiro em que `fim == inicio + N períodos` ou `fim == inicio + N períodos - 1 dia`, com
 *    o estouro do fim de mês cortado e sempre a partir do início (nunca em cadeia). N de 1 a 120.
 *  - O 1º vencimento (AR4) fica entre `inicio` e `inicio + 1 período`, os dois dias valendo.
 *  - O vencimento da parcela k é `1º vencimento + (k - 1) períodos`, a partir do 1º vencimento. Exceção: se
 *    o 1º vencimento é o último dia de um mês mais curto que o dia do início (31/01 -> 28/02), vale o dia do início.
 *  - As vencidas (AR5) são as de vencimento até o dia dado, inclusive.
 */
final class PeriodoDoContrato
{
    public const MAXIMO_DE_PARCELAS = 120;

    /** @return int N, de 1 a 120; lança DomainException com a frase da FA1 */
    public static function numeroDeParcelas(string $inicio, string $fim, string $periodicidade): int
    {
        $ini = self::dia($inicio);
        $fi = self::dia($fim);
        self::periodicidade($periodicidade);

        if ($fi <= $ini) {
            throw new DomainException('O fim do contrato tem de ser depois do início.');
        }

        // Busca o menor N cujo término (exato ou na véspera) é o fim. Para em 121: acima do limite não importa mais.
        for ($n = 1; $n <= self::MAXIMO_DE_PARCELAS + 1; $n++) {
            $depois = self::somar($ini, $periodicidade, $n);
            if ($depois->equalTo($fi) || $depois->subDay()->equalTo($fi)) {
                if ($n > self::MAXIMO_DE_PARCELAS) {
                    throw new DomainException(self::FRASE_MAXIMO);
                }

                return $n;
            }
            if ($depois->subDay() > $fi) {
                // O fim ficou entre N - 1 e N: não fecha períodos inteiros.
                throw new DomainException(self::frasePeriodosInteiros($ini, $periodicidade, $n - 1));
            }
        }

        throw new DomainException(self::FRASE_MAXIMO);
    }

    /** O padrão do 1º vencimento: o início mais um período. */
    public static function primeiroVencimentoPadrao(string $inicio, string $periodicidade): string
    {
        self::periodicidade($periodicidade);

        return self::somar(self::dia($inicio), $periodicidade, 1)->toDateString();
    }

    /** O 1º vencimento tem de ficar entre o início e o início mais um período, os dois dias valendo. */
    public static function conferirPrimeiroVencimento(string $inicio, string $periodicidade, string $primeiroVencimento): void
    {
        $ini = self::dia($inicio);
        $limite = self::somar($ini, self::periodicidade($periodicidade), 1);
        $pv = self::dia($primeiroVencimento);

        if ($pv < $ini || $pv > $limite) {
            throw new DomainException('O 1º vencimento tem de ficar entre '.self::br($ini).', o início do contrato, e '.self::br($limite).'.');
        }
    }

    /** O vencimento da parcela k (1 a N). `$primeiroVencimento` nulo: o contrato antigo (início + k períodos). */
    public static function vencimento(string $inicio, string $periodicidade, ?string $primeiroVencimento, int $k): string
    {
        self::periodicidade($periodicidade);
        if ($k < 1) {
            throw new DomainException('A parcela começa na 1ª.');
        }

        $ini = self::dia($inicio);
        $ancora = $primeiroVencimento === null
            ? self::somar($ini, $periodicidade, 1)
            : self::dia($primeiroVencimento);

        $passos = $k - 1;
        $ultimoDiaDoMes = $ancora->day === $ancora->daysInMonth;
        if ($ultimoDiaDoMes && $ancora->day < $ini->day) {
            // A exceção do fim de mês: o dia do início vale, cortado no que o mês tem.
            $base = $ancora->startOfMonth();
            $alvo = $periodicidade === 'mensal' ? $base->addMonthsNoOverflow($passos) : $base->addYearsNoOverflow($passos);

            return $alvo->setDay(min($ini->day, $alvo->daysInMonth))->toDateString();
        }

        return self::somar($ancora, $periodicidade, $passos)->toDateString();
    }

    /** @return list<string> os vencimentos das parcelas 1 a N */
    public static function vencimentos(string $inicio, string $periodicidade, ?string $primeiroVencimento, int $n): array
    {
        $lista = [];
        for ($k = 1; $k <= $n; $k++) {
            $lista[] = self::vencimento($inicio, $periodicidade, $primeiroVencimento, $k);
        }

        return $lista;
    }

    /** Quantas das N parcelas vencem até o dia dado (inclusive). */
    public static function vencidasAte(string $inicio, string $periodicidade, ?string $primeiroVencimento, int $n, string $dia): int
    {
        $limite = self::dia($dia)->toDateString();
        $vencidas = 0;
        for ($k = 1; $k <= $n; $k++) {
            if (self::vencimento($inicio, $periodicidade, $primeiroVencimento, $k) <= $limite) {
                $vencidas++;
            }
        }

        return $vencidas;
    }

    /** As pagas antes do Bovino vão de 0 até as que já venceram. */
    public static function conferirParcelasAntes(int $parcelasAntes, int $vencidas): void
    {
        if ($parcelasAntes < 0 || $parcelasAntes > $vencidas) {
            // A frase da FA1 é a do plural; o singular e o zero são a mais perto dela.
            $frase = match (true) {
                $vencidas === 0 => 'Nenhuma parcela venceu até hoje: não há parcela paga antes do Bovino.',
                $vencidas === 1 => 'Só 1 parcela venceu até hoje: as pagas antes do Bovino podem ser no máximo 1.',
                default => "Só {$vencidas} parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo {$vencidas}.",
            };
            throw new DomainException($frase);
        }
    }

    private const FRASE_MAXIMO = 'O contrato pode ter no máximo 120 parcelas.';

    private static function frasePeriodosInteiros(CarbonImmutable $ini, string $periodicidade, int $baixo): string
    {
        $mensal = $periodicidade === 'mensal';
        $unidade = fn (int $n) => $n.($mensal ? ($n === 1 ? ' mês' : ' meses') : ($n === 1 ? ' ano' : ' anos'));
        $termino = fn (int $n) => self::br(self::somar($ini, $periodicidade, $n)->subDay()).' ('.$unidade($n).')';

        $inicioDaFrase = $mensal
            ? 'Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em '
            : 'Com parcelas anuais, o contrato tem de fechar anos inteiros: termine em ';

        if ($baixo < 1) {
            // Fim a menos de um período do início: só há o de cima (a frase da FA1 sem a primeira opção).
            return $inicioDaFrase.$termino(1).'.';
        }
        if ($baixo >= self::MAXIMO_DE_PARCELAS) {
            return $baixo > self::MAXIMO_DE_PARCELAS
                ? self::FRASE_MAXIMO
                : $inicioDaFrase.$termino($baixo).'.';
        }

        return $inicioDaFrase.$termino($baixo).' ou em '.$termino($baixo + 1).'.';
    }

    private static function somar(CarbonImmutable $dia, string $periodicidade, int $n): CarbonImmutable
    {
        return $periodicidade === 'mensal' ? $dia->addMonthsNoOverflow($n) : $dia->addYearsNoOverflow($n);
    }

    private static function periodicidade(string $periodicidade): string
    {
        if (! in_array($periodicidade, ['mensal', 'anual'], true)) {
            throw new DomainException("A periodicidade tem de ser 'mensal' ou 'anual'.");
        }

        return $periodicidade;
    }

    private static function dia(string $data): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', substr($data, 0, 10))->startOfDay();
    }

    private static function br(CarbonImmutable $dia): string
    {
        return $dia->format('d/m/Y');
    }
}
