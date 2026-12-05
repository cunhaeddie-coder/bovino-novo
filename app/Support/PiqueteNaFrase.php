<?php

namespace App\Support;

/**
 * O piquete nas frases (DAp14, 04/12/2026). O nome é texto livre e o sistema não sabe o
 * gênero dele, então dentro da frase o nome vem depois da palavra "piquete" e o artigo é
 * sempre o de "piquete" (masculino), escrito pela frase: "o ", "do ", "no ", "para o ".
 * "Grota" dá "piquete Grota"; o nome que já começa pela palavra ("Piquete 3", "piquete do
 * meio") vai sozinho. "Piquetão" e "Piqueteiro" não contam: depois de "piquete" não pode
 * vir outra letra. O rótulo (o nome sem artigo nem preposição) não usa esta ajuda.
 */
class PiqueteNaFrase
{
    public static function de(string $nome): string
    {
        $nome = trim($nome);

        return preg_match('/^piquete(?!\p{L})/iu', $nome) ? $nome : "piquete {$nome}";
    }
}
