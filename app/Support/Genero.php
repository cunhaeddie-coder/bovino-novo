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
            default => ucfirst($papel),
        };
    }
}
