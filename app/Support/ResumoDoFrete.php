<?php

namespace App\Support;

use App\Models\OrdemFrete;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * As frases do pedido de frete (FFR1): "38 bois", "38 bois de Corguinho (MS) a Campo Grande (MS)". O pedido de antes do pacote 6, sem
 * os campos novos, não tem resumo: a tela mostra "Frete #8".
 */
final class ResumoDoFrete
{
    public static function completo(OrdemFrete $ordem): bool
    {
        return $ordem->cabecas !== null && $ordem->origem_cidade !== null && $ordem->destino_cidade !== null && $ordem->data_desejada !== null;
    }

    /** "38 bois", "22 novilhas", "38 animais"; nulo no pedido antigo. */
    public static function animais(OrdemFrete $ordem): ?string
    {
        return $ordem->cabecas === null ? null : RotuloDoAnimal::grupoDe((int) $ordem->cabecas, $ordem->sexo, $ordem->categoria);
    }

    /** "Corguinho (MS) a Campo Grande (MS)". */
    public static function trecho(OrdemFrete $ordem): string
    {
        return "{$ordem->origem_cidade} ({$ordem->origem_uf}) a {$ordem->destino_cidade} ({$ordem->destino_uf})";
    }

    /** "38 bois de Corguinho (MS) a Campo Grande (MS)"; no pedido antigo, "Frete #8". */
    public static function frase(OrdemFrete $ordem): string
    {
        return self::completo($ordem) ? self::animais($ordem).' de '.self::trecho($ordem) : "Frete #{$ordem->id}";
    }

    public static function dia(\DateTimeInterface|string $dia): string
    {
        return Carbon::parse($dia)->format('d/m/Y');
    }

    public static function dinheiro(float|string $valor): string
    {
        return 'R$ '.number_format((float) $valor, 2, ',', '.');
    }

    /** O telefone guardado só com números, na forma da tela: (67) 99812-3456. */
    public static function telefone(?string $digitos): ?string
    {
        if ($digitos === null || ! preg_match('/^(\d{2})(\d{4,5})(\d{4})$/', $digitos, $p)) {
            return $digitos;
        }

        return "({$p[1]}) {$p[2]}-{$p[3]}";
    }

    /** O dia de uma coluna DATE (o "Feito em" do frete): não é um instante, não passa pelo fuso da fazenda. */
    public static function diaDaData(?CarbonInterface $data): ?string
    {
        return $data?->format('Y-m-d');
    }
}
