<?php

namespace App\Http\Controllers\Api\Concerns;

use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * LC2.3 (E4-A2.10): campo que a rota não conhece é recusado com 422, nunca ignorado. `diaObrigatorio` diz "Informe a data."
 * (desenho 5) quando o corpo vem sem o dia.
 */
trait RecusaCampoDesconhecido
{
    /** @param  list<string>  $conhecidos */
    private function recusarCampoDesconhecido(Request $request, array $conhecidos): void
    {
        $fora = array_diff(array_keys($request->all()), $conhecidos);
        if ($fora !== []) {
            throw ValidationException::withMessages([array_values($fora)[0] => 'Campo desconhecido.']);
        }
    }

    /** @param  list<string>  $conhecidos */
    private function recusarChaveDesconhecida(array $itens, array $conhecidos, string $prefixo): void
    {
        foreach ($itens as $i => $item) {
            $fora = is_array($item) ? array_diff(array_keys($item), $conhecidos) : [];
            if ($fora !== []) {
                throw ValidationException::withMessages(["{$prefixo}.{$i}.".array_values($fora)[0] => 'Campo desconhecido.']);
            }
        }
    }

    private function diaObrigatorio(Request $request): string
    {
        $dia = $request->input('data');
        if ($dia === null || $dia === '') {
            throw new DomainException('Informe a data.');
        }
        $request->validate(['data' => ['date_format:Y-m-d']]);

        return (string) $dia;
    }
}
