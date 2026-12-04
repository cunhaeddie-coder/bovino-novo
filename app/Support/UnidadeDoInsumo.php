<?php

namespace App\Support;

use App\Models\Insumo;

/**
 * DAc3 (acertos da etapa 2): a lista de unidades do insumo é do sistema, para
 * todas as fazendas, e o nome certo (singular e plural) para as mensagens.
 */
class UnidadeDoInsumo
{
    /** @var array<string, array{0: string, 1: string}> */
    private const NOMES = [
        'dose' => ['dose', 'doses'],
        'ml' => ['mL', 'mL'],
        'litro' => ['litro', 'litros'],
        'kg' => ['kg', 'kg'],
        'saco' => ['saco', 'sacos'],
        'frasco' => ['frasco', 'frascos'],
        'unidade' => ['unidade', 'unidades'],
        'm' => ['m', 'm'],
    ];

    /** @return array<int, string> */
    public static function lista(): array
    {
        return Insumo::UNIDADES;
    }

    public static function valida(?string $unidade): bool
    {
        return $unidade !== null && in_array($unidade, self::lista(), true);
    }

    /** "dose, mL, litro, kg, saco, frasco, unidade ou m" */
    public static function listaParaMensagem(): string
    {
        $nomes = array_map(fn (string $u) => self::NOMES[$u][0], self::lista());
        $ultimo = array_pop($nomes);

        return implode(', ', $nomes).' ou '.$ultimo;
    }

    public static function nome(?string $unidade, bool $plural): ?string
    {
        if ($unidade === null || ! isset(self::NOMES[$unidade])) {
            return null;
        }

        return self::NOMES[$unidade][$plural ? 1 : 0];
    }

    /** "17", "2,5", "1.000" — sem casas quando inteira, com vírgula quando não. */
    public static function numero(float|string $quantidade): string
    {
        $valor = round((float) $quantidade, 2);
        if ($valor == floor($valor)) {
            return number_format($valor, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($valor, 2, ',', '.'), '0'), ',');
    }

    /** "17 doses", "1 dose", "2,5 litros", "1.000 m"; sem unidade, só o número. */
    public static function quantidade(float|string $quantidade, ?string $unidade): string
    {
        $numero = self::numero($quantidade);
        $nome = self::nome($unidade, (float) $quantidade != 1.0);

        return $nome === null ? $numero : "{$numero} {$nome}";
    }

    /** "Só há 17 doses de X no estoque." (sem unidade: "Só há 17 de X no estoque."). */
    public static function quantidadeDe(float|string $quantidade, ?string $unidade, string $nomeDoInsumo): string
    {
        $numero = self::numero($quantidade);
        $nome = self::nome($unidade, (float) $quantidade != 1.0);

        return $nome === null ? "{$numero} de {$nomeDoInsumo}" : "{$numero} {$nome} de {$nomeDoInsumo}";
    }
}
