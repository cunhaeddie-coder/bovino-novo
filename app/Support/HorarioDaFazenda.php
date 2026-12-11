<?php

namespace App\Support;

use App\Models\Fazenda;
use DomainException;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * O horário de cada estado (DAr13, 08/12/2026; INV-071). Cada fazenda guarda o horário do
 * estado dela em `fazendas.fuso`, que nunca fica em branco. A tabela das 27 UF é a mesma do
 * `lib/horario.ts` do site; os testes dos dois lados a conferem. O Amazonas tem dois horários
 * e a escolha não se adivinha: quem cria a fazenda informa.
 */
final class HorarioDaFazenda
{
    public const BRASILIA = 'America/Sao_Paulo';

    /**
     * O instante em horário de Brasília, para o que não tem fazenda (os e-mails da conta: "em 02/12/2026, às 14:05").
     * Fica aqui porque só este arquivo e o `HojeDaFazenda` conhecem um horário pelo nome (HojeSoNaAjudaTest).
     */
    public static function emBrasilia(\DateTimeInterface $instante): Carbon
    {
        return Carbon::instance($instante)->setTimezone(self::BRASILIA);
    }

    public const AMAZONAS = ['America/Manaus', 'America/Eirunepe'];

    /** @var array<string, string> as 26 UF fora o Amazonas */
    public const POR_ESTADO = [
        'AC' => 'America/Rio_Branco',
        'AL' => 'America/Maceio',
        'AP' => 'America/Belem',
        'BA' => 'America/Bahia',
        'CE' => 'America/Fortaleza',
        'DF' => self::BRASILIA,
        'ES' => self::BRASILIA,
        'GO' => self::BRASILIA,
        'MA' => 'America/Fortaleza',
        'MG' => self::BRASILIA,
        'MS' => 'America/Campo_Grande',
        'MT' => 'America/Cuiaba',
        'PA' => 'America/Belem',
        'PB' => 'America/Fortaleza',
        'PE' => 'America/Recife',
        'PI' => 'America/Fortaleza',
        'PR' => self::BRASILIA,
        'RJ' => self::BRASILIA,
        'RN' => 'America/Fortaleza',
        'RO' => 'America/Porto_Velho',
        'RR' => 'America/Boa_Vista',
        'RS' => self::BRASILIA,
        'SC' => self::BRASILIA,
        'SE' => 'America/Maceio',
        'SP' => self::BRASILIA,
        'TO' => 'America/Araguaina',
    ];

    /** O horário do estado; no Amazonas, o que a pessoa escolheu. */
    public static function doEstado(?string $estado, ?string $fusoDoAmazonas = null): string
    {
        if ($estado === null || $estado === '') {
            return self::BRASILIA;
        }

        if ($estado === 'AM') {
            if (! in_array($fusoDoAmazonas, self::AMAZONAS, true)) {
                throw new DomainException('Escolha o horário da fazenda.');
            }

            return $fusoDoAmazonas;
        }

        return self::POR_ESTADO[$estado] ?? throw new DomainException('Escolha o estado.');
    }

    /** Os dois horários marcam a mesma hora agora (MS e MT: nomes diferentes, mesma hora). Compara a hora, não o nome. */
    public static function mesmaHora(string $horario, string $outro): bool
    {
        $agora = Carbon::now();

        return $agora->copy()->setTimezone($horario)->utcOffset() === $agora->copy()->setTimezone($outro)->utcOffset();
    }

    /** Chamado pelo `saving` do modelo Fazenda: a última barreira (Princípio 4b). */
    public static function acertar(Fazenda $fazenda): void
    {
        $estado = $fazenda->estado;

        if ($estado === 'AM') {
            if (! in_array($fazenda->fuso, self::AMAZONAS, true)) {
                throw new LogicException('Fazenda no Amazonas precisa da escolha do horário.');
            }

            return;
        }

        $esperado = self::doEstado($estado);
        if ($fazenda->isDirty('fuso') && $fazenda->fuso !== null && $fazenda->fuso !== $esperado) {
            throw new LogicException('O horário da fazenda sai do estado: não se põe à mão.');
        }

        $fazenda->fuso = $esperado;
    }
}
