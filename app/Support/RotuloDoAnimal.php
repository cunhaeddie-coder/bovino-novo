<?php

namespace App\Support;

/**
 * O animal nas frases de recusa e de aviso (DAp7, contrato fechado em 04/12/2026):
 * "o garrote nº 21", "a vaca nº 9", "o jovem nº 21" (sem o sexo), "o nº 21" (sem
 * categoria). A tabela é a do `nomeDoAnimal` do site (lib/animal.ts): bezerro e
 * bezerra, garrote e novilha, boi e vaca, touro.
 */
class RotuloDoAnimal
{
    /** categoria => [macho, fêmea] */
    private const NOMES = [
        'bezerro' => ['bezerro', 'bezerra'],
        'jovem' => ['garrote', 'novilha'],
        'adulto' => ['boi', 'vaca'],
        'reprodutor' => ['touro', null],
    ];

    /** O nome da categoria, quando o sexo não diz mais que isso (singular, plural). */
    private const NOMES_DA_CATEGORIA = [
        'bezerro' => ['bezerro', 'bezerros'],
        'jovem' => ['jovem', 'jovens'],
        'adulto' => ['adulto', 'adultos'],
        'reprodutor' => ['reprodutor', 'reprodutores'],
    ];

    private const PLURAIS = ['boi' => 'bois', 'touro' => 'touros', 'jovem' => 'jovens', 'adulto' => 'adultos', 'reprodutor' => 'reprodutores'];

    private const FEMININOS = ['bezerra', 'novilha', 'vaca'];

    public static function de(?string $sexo, ?string $categoria, int $id, bool $inicioDeFrase = false): string
    {
        $nome = self::nome($sexo, $categoria);
        $feminino = $nome !== null && in_array($nome, self::FEMININOS, true);
        $artigo = $feminino ? 'a' : 'o';
        $rotulo = $nome === null ? "{$artigo} nº {$id}" : "{$artigo} {$nome} nº {$id}";

        return $inicioDeFrase ? mb_strtoupper(mb_substr($rotulo, 0, 1)).mb_substr($rotulo, 1) : $rotulo;
    }

    /** O grupo na frase: "22 bois", "15 novilhas"; com sexos ou categorias diferentes, "38 animais". */
    public static function grupo(array $animais): string
    {
        $n = count($animais);
        $nomes = [];
        foreach ($animais as $animal) {
            $nomes[self::nome($animal->sexo ?? null, $animal->categoria ?? null) ?? ''] = true;
        }
        if (count($nomes) !== 1 || array_key_first($nomes) === '') {
            return $n === 1 ? '1 animal' : "{$n} animais";
        }
        $nome = (string) array_key_first($nomes);
        $plural = self::PLURAIS[$nome] ?? $nome.'s';

        return $n === 1 ? "1 {$nome}" : "{$n} {$plural}";
    }

    /** O grupo de um pedido de frete: "38 bois", "22 novilhas"; sem sexo ou categoria (misturados), "38 animais". */
    public static function grupoDe(int $quantos, ?string $sexo, ?string $categoria): string
    {
        $nome = $sexo === null || $categoria === null ? null : self::nome($sexo, $categoria);
        if ($nome === null) {
            return $quantos === 1 ? '1 animal' : "{$quantos} animais";
        }
        $plural = self::PLURAIS[$nome] ?? $nome.'s';

        return $quantos === 1 ? "1 {$nome}" : "{$quantos} {$plural}";
    }

    /** O plural da categoria, para "Só há 3 jovens no lote." (PG11). */
    public static function pluralDaCategoria(string $categoria): string
    {
        return self::NOMES_DA_CATEGORIA[$categoria][1] ?? $categoria;
    }

    /** O singular da categoria, para "Só há 1 jovem no lote.". */
    public static function singularDaCategoria(string $categoria): string
    {
        return self::NOMES_DA_CATEGORIA[$categoria][0] ?? $categoria;
    }

    private static function nome(?string $sexo, ?string $categoria): ?string
    {
        if ($categoria === null || ! isset(self::NOMES[$categoria])) {
            return null;
        }
        $indice = match ($sexo) {
            'macho' => 0,
            'femea' => 1,
            default => null,
        };
        $par = $indice === null ? null : self::NOMES[$categoria][$indice];

        return $par ?? self::NOMES_DA_CATEGORIA[$categoria][0];
    }
}
