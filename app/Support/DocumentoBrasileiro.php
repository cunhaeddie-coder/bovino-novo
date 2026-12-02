<?php

namespace App\Support;

/**
 * Conta do dígito verificador de CPF e CNPJ (módulo 11, algoritmo público
 * padrão). Tirada do KycService para o KycService e o FornecedorService
 * usarem a mesma. Recebe só dígitos.
 */
class DocumentoBrasileiro
{
    public static function cpfValido(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || ! ctype_digit($cpf) || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }

        for ($posicao = 9; $posicao <= 10; $posicao++) {
            $soma = 0;
            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cpf[$i] * (($posicao + 1) - $i);
            }
            $resto = $soma % 11;
            $digitoEsperado = $resto < 2 ? 0 : 11 - $resto;
            if ((int) $cpf[$posicao] !== $digitoEsperado) {
                return false;
            }
        }

        return true;
    }

    public static function cnpjValido(string $cnpj): bool
    {
        if (strlen($cnpj) !== 14 || ! ctype_digit($cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj) === 1) {
            return false;
        }

        $pesosPrimeiroDigito = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $pesosSegundoDigito = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];

        foreach ([$pesosPrimeiroDigito, $pesosSegundoDigito] as $pesos) {
            $posicao = count($pesos);
            $soma = 0;
            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cnpj[$i] * $pesos[$i];
            }
            $resto = $soma % 11;
            $digitoEsperado = $resto < 2 ? 0 : 11 - $resto;
            if ((int) $cnpj[$posicao] !== $digitoEsperado) {
                return false;
            }
        }

        return true;
    }
}
