<?php

namespace App\Support;

use DomainException;

/**
 * Valida e expande os grupos de animais da Compra e do rebanho existente.
 * Saída: lista por animal ['valor','sexo','categoria','raca','mae_indice'], na ordem dos
 * grupos, com a cria logo depois da mãe. 'valor' é string com 2 casas ("2350.00").
 */
class GruposDeAnimais
{
    public const SEXOS = ['macho', 'femea', 'a_sexar'];

    public const CATEGORIAS = ['bezerro', 'jovem', 'adulto', 'reprodutor'];

    public const LIMITE_ANIMAIS = 1000;

    public const RACA_MAXIMO = 60;

    public static function paraCompra(array $grupos): array
    {
        return self::expandir($grupos, true);
    }

    public static function paraRebanhoExistente(array $grupos): array
    {
        return self::expandir($grupos, false);
    }

    private static function expandir(array $grupos, bool $compra): array
    {
        if ($grupos === []) {
            throw new DomainException('Informe ao menos um grupo de animais.');
        }

        $animais = [];
        foreach (array_values($grupos) as $i => $grupo) {
            $n = $i + 1;
            if (! is_array($grupo)) {
                throw new DomainException("Grupo {$n}: inválido.");
            }

            $quantidade = self::quantidade($grupo['quantidade'] ?? null, $n);
            $sexo = $grupo['sexo'] ?? null;
            if (! is_string($sexo) || ! in_array($sexo, self::SEXOS, true)) {
                throw new DomainException("Grupo {$n}: sexo deve ser macho, femea ou a_sexar.");
            }
            $categoria = $grupo['categoria'] ?? null;
            if (! is_string($categoria) || ! in_array($categoria, self::CATEGORIAS, true)) {
                throw new DomainException("Grupo {$n}: categoria é obrigatória (bezerro, jovem, adulto ou reprodutor).");
            }
            if ($categoria === 'reprodutor' && $sexo !== 'macho') {
                throw new DomainException("Grupo {$n}: reprodutor é só macho.");
            }
            $raca = self::raca($grupo['raca'] ?? null, "Grupo {$n}: raça");

            $valores = self::valoresDoGrupo($grupo, $compra, $quantidade, "Grupo {$n}");

            $cria = null;
            if (array_key_exists('cria', $grupo) && $grupo['cria'] !== null) {
                if (! $compra) {
                    throw new DomainException("Grupo {$n}: cria só existe na compra.");
                }
                if (! is_array($grupo['cria'])) {
                    throw new DomainException("Grupo {$n}: cria inválida.");
                }
                if ($sexo !== 'femea' || ! in_array($categoria, ['jovem', 'adulto'], true)) {
                    throw new DomainException("Grupo {$n}: a mãe precisa ser fêmea jovem ou adulta.");
                }
                $criaSexo = $grupo['cria']['sexo'] ?? null;
                if (! is_string($criaSexo) || ! in_array($criaSexo, self::SEXOS, true)) {
                    throw new DomainException("Grupo {$n}: sexo da cria deve ser macho, femea ou a_sexar.");
                }
                $cria = [
                    'sexo' => $criaSexo,
                    'raca' => self::raca($grupo['cria']['raca'] ?? null, "Grupo {$n}: raça da cria"),
                    'valores' => self::valoresDoGrupo($grupo['cria'], true, $quantidade, "Grupo {$n}: cria"),
                ];
            }

            $porPar = $cria === null ? 1 : 2;
            if (count($animais) + $porPar * $quantidade > self::LIMITE_ANIMAIS) {
                throw new DomainException("Grupo {$n}: limite de 1.000 animais por registro (contando as crias); registre o resto separado.");
            }

            for ($k = 0; $k < $quantidade; $k++) {
                $animais[] = [
                    'valor' => self::formatar($valores[$k]),
                    'sexo' => $sexo,
                    'categoria' => $categoria,
                    'raca' => $raca,
                    'mae_indice' => null,
                ];
                if ($cria !== null) {
                    $animais[] = [
                        'valor' => self::formatar($cria['valores'][$k]),
                        'sexo' => $cria['sexo'],
                        'categoria' => 'bezerro',
                        'raca' => $cria['raca'],
                        'mae_indice' => count($animais) - 1,
                    ];
                }
            }
        }

        return $animais;
    }

    private static function quantidade(mixed $v, int $n): int
    {
        if (is_string($v) && preg_match('/^[0-9]+$/', $v)) {
            $v = (int) $v;
        }
        if (! is_int($v) || $v < 1) {
            throw new DomainException("Grupo {$n}: quantidade deve ser um número inteiro de 1 em diante.");
        }

        return $v;
    }

    public static function raca(mixed $v, string $rotulo): ?string
    {
        if ($v === null) {
            return null;
        }
        if (! is_string($v)) {
            throw new DomainException("{$rotulo} inválida.");
        }
        $v = trim(preg_replace('/\s+/u', ' ', $v));
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > self::RACA_MAXIMO) {
            throw new DomainException("{$rotulo} aceita até ".self::RACA_MAXIMO.' caracteres.');
        }

        return $v;
    }

    /**
     * @return list<int> centavos por animal do grupo
     */
    private static function valoresDoGrupo(array $dados, bool $compra, int $quantidade, string $rotulo): array
    {
        if (! $compra) {
            if (array_key_exists('preco_por_cabeca', $dados) || array_key_exists('valor_total', $dados)) {
                throw new DomainException("{$rotulo}: no rebanho existente só vale valor_por_cabeca.");
            }
            if (($dados['valor_por_cabeca'] ?? null) === null) {
                throw new DomainException("{$rotulo}: informe valor_por_cabeca.");
            }

            return array_fill(0, $quantidade, self::centavos($dados['valor_por_cabeca'], "{$rotulo}: valor_por_cabeca"));
        }

        $temCabeca = ($dados['preco_por_cabeca'] ?? null) !== null;
        $temTotal = ($dados['valor_total'] ?? null) !== null;
        if ($temCabeca === $temTotal) {
            throw new DomainException($temCabeca
                ? "{$rotulo}: informe só um entre preco_por_cabeca e valor_total."
                : "{$rotulo}: informe preco_por_cabeca ou valor_total.");
        }
        if ($temCabeca) {
            return array_fill(0, $quantidade, self::centavos($dados['preco_por_cabeca'], "{$rotulo}: preco_por_cabeca"));
        }

        $total = self::centavos($dados['valor_total'], "{$rotulo}: valor_total");
        try {
            return DivisaoIgual::dividirCentavos($total, $quantidade);
        } catch (DomainException) {
            throw new DomainException("{$rotulo}: o valor_total não dá ao menos R$ 0,01 para cada animal.");
        }
    }

    private static function centavos(mixed $v, string $rotulo): int
    {
        $texto = 'x';
        if (is_int($v)) {
            $texto = (string) $v;
        } elseif (is_float($v) && abs($v * 100 - round($v * 100)) <= 1e-6) {
            $texto = number_format($v, 2, '.', '');
        } elseif (is_string($v)) {
            $texto = trim($v);
        }

        if (! preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/', $texto, $m)) {
            throw new DomainException("{$rotulo}: valor deve ser positivo, com até 2 casas decimais.");
        }
        $centavos = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        if ($centavos <= 0) {
            throw new DomainException("{$rotulo}: valor deve ser maior que zero.");
        }

        return $centavos;
    }

    private static function formatar(int $centavos): string
    {
        return intdiv($centavos, 100).'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }
}
