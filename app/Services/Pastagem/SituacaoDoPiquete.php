<?php

namespace App\Services\Pastagem;

use App\Models\Piquete;
use DateTimeImmutable;

/**
 * A situação do piquete (DAp6, INV-069): a que veio à mão, ou a calculada da
 * linha do tempo (Em uso, Em descanso, Disponível). Nada é guardado.
 */
class SituacaoDoPiquete
{
    /**
     * @param  array{animais: int, vazio_desde: ?string, em_uso_desde: ?string, ja_recebeu: bool}  $linha  a leitura de LinhaDoTempoDoPiquete
     * @return array{codigo: string, desde: ?string, dias: ?int, prazo: ?int}
     */
    public static function de(Piquete $piquete, array $linha, string $hoje): array
    {
        $manual = $piquete->situacao_manual;
        if ($manual !== null) {
            $desde = substr((string) $piquete->situacao_manual_desde, 0, 10);

            return ['codigo' => $manual, 'desde' => $desde, 'dias' => self::dias($desde, $hoje), 'prazo' => null];
        }

        $descanso = $piquete->dias_descanso === null ? null : (int) $piquete->dias_descanso;

        if ($linha['animais'] > 0) {
            $desde = $linha['em_uso_desde'];

            return [
                'codigo' => 'em_uso', 'desde' => $desde, 'dias' => self::dias($desde, $hoje),
                'prazo' => $piquete->dias_uso === null ? null : (int) $piquete->dias_uso,
            ];
        }

        $desde = $linha['vazio_desde'];
        if ($desde === null) {
            return ['codigo' => 'disponivel', 'desde' => null, 'dias' => null, 'prazo' => $descanso];
        }

        $dias = self::dias($desde, $hoje);

        return [
            'codigo' => $descanso !== null && $dias >= $descanso ? 'disponivel' : 'em_descanso',
            'desde' => $desde, 'dias' => $dias, 'prazo' => $descanso,
        ];
    }

    public static function dias(?string $desde, string $hoje): ?int
    {
        if ($desde === null) {
            return null;
        }

        return (new DateTimeImmutable($desde))->diff(new DateTimeImmutable($hoje))->days;
    }
}
