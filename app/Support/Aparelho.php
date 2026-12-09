<?php

namespace App\Support;

/**
 * DA6/P9: o navegador e o sistema que a Minha conta mostra, tirados do `user_agent` da sessão.
 * Sem endereço e sem localização. O que não se reconhece vira "desconhecido".
 */
class Aparelho
{
    public const NAVEGADOR_DESCONHECIDO = 'Navegador desconhecido';

    public const SISTEMA_DESCONHECIDO = 'Sistema desconhecido';

    /** @return array{navegador: string, sistema: string} */
    public static function de(?string $agente): array
    {
        $agente = (string) $agente;

        return ['navegador' => self::navegador($agente), 'sistema' => self::sistema($agente)];
    }

    private static function navegador(string $agente): string
    {
        return match (true) {
            (bool) preg_match('~\bEdg(e|A|iOS)?/~', $agente) => 'Edge',
            str_contains($agente, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($agente, 'OPR/') || str_contains($agente, 'Opera') => self::NAVEGADOR_DESCONHECIDO,
            str_contains($agente, 'Firefox/') || str_contains($agente, 'FxiOS/') => 'Firefox',
            str_contains($agente, 'Chrome/') || str_contains($agente, 'CriOS/') => 'Chrome',
            str_contains($agente, 'Safari/') && str_contains($agente, 'Version/') => 'Safari',
            default => self::NAVEGADOR_DESCONHECIDO,
        };
    }

    private static function sistema(string $agente): string
    {
        return match (true) {
            str_contains($agente, 'iPhone') => 'iPhone',
            str_contains($agente, 'iPad') => 'iPad',
            str_contains($agente, 'Android') => 'Android',
            str_contains($agente, 'Windows') => 'Windows',
            str_contains($agente, 'Macintosh') || str_contains($agente, 'Mac OS X') => 'Mac',
            str_contains($agente, 'Linux') || str_contains($agente, 'X11') => 'Linux',
            default => self::SISTEMA_DESCONHECIDO,
        };
    }
}
