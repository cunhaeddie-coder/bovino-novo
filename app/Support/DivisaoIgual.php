<?php

namespace App\Support;

use DomainException;

/**
 * Divisão de um total em partes iguais, em centavos inteiros (sem float na conta).
 * Cada parte, menos a última, é o total dividido arredondado ao centavo mais próximo;
 * a última leva o que sobrar. Parte com valor menor ou igual a zero é recusada.
 */
class DivisaoIgual
{
    /**
     * @param  float|int|string  $total  valor em reais, com até 2 casas
     * @return list<float> valores em reais, na ordem; somam exatamente o total
     */
    public static function dividir(float|int|string $total, int $quantidade): array
    {
        $centavos = (int) round(((float) $total) * 100);

        return array_map(fn (int $c) => (float) ($c / 100), self::dividirCentavos($centavos, $quantidade));
    }

    /**
     * @return list<int> centavos por animal
     */
    public static function dividirCentavos(int $totalCentavos, int $quantidade): array
    {
        if ($quantidade < 1) {
            throw new DomainException('Divisão recusada: a quantidade precisa ser ao menos 1.');
        }

        // Arredondamento do meio para cima, em inteiros: round(total / n).
        $base = intdiv(2 * $totalCentavos + $quantidade, 2 * $quantidade);
        $ultimo = $totalCentavos - $base * ($quantidade - 1);

        if ($base <= 0 || $ultimo <= 0) {
            throw new DomainException('Divisão recusada: o valor total não dá ao menos R$ 0,01 para cada animal.');
        }

        $partes = array_fill(0, $quantidade - 1, $base);
        $partes[] = $ultimo;

        return $partes;
    }
}
