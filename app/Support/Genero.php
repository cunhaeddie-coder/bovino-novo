<?php

namespace App\Support;

/**
 * O gênero da conta e o nome do papel pelo gênero (DA8c). O único lugar da API com o nome do papel: uma troca futura
 * do nome ("Produtor"/"Produtora") muda só aqui. O código do papel continua `dono`.
 */
class Genero
{
    public const MASCULINO = 'masculino';

    public const FEMININO = 'feminino';

    public const VALORES = [self::MASCULINO, self::FEMININO];

    public static function rotulo(?string $genero): string
    {
        return match ($genero) {
            self::MASCULINO => 'Masculino',
            self::FEMININO => 'Feminino',
            default => 'Não informado',
        };
    }

    public static function papel(string $papel, ?string $genero): string
    {
        return match ($papel) {
            'dono' => $genero === self::FEMININO ? 'Produtora' : 'Produtor',
            'gerente' => 'Gerente',
            'vaqueiro' => $genero === self::FEMININO ? 'Vaqueira' : 'Vaqueiro',
            default => ucfirst($papel),
        };
    }

    /** A menção geral ao papel, no meio de uma frase ("produtor", sem gênero; PR1 e PR2, 11/12/2026). */
    public static function mencaoGeral(string $papel): string
    {
        return mb_strtolower(self::papel($papel, null));
    }

    /** "o único produtor" ou "a única produtora", pelo gênero de quem lê (PR2, 11/12/2026); sem gênero, o masculino. */
    public static function unico(string $papel, ?string $genero): string
    {
        return $genero === self::FEMININO
            ? 'a única '.mb_strtolower(self::papel($papel, self::FEMININO))
            : 'o único '.self::mencaoGeral($papel);
    }
}
