<?php

namespace App\Support\Rebanho;

use App\Support\Raca;

/** Os dias de gestação pela raça (PA9; a lista é a da TA3 das frases do pacote 2, aprovada em 23/12/2026). */
final class DiasDeGestacao
{
    public const ZEBUINAS = 292;

    public const TAURINAS = 282;

    public const CRUZADAS = 286;

    public const OUTRAS = 285;

    private const NOMES = [
        self::ZEBUINAS => ['nelore', 'nelore mocho', 'gir', 'gir leiteiro', 'guzera', 'brahman', 'tabapua', 'indubrasil', 'sindi'],
        self::TAURINAS => ['angus', 'aberdeen angus', 'red angus', 'hereford', 'holandes', 'holandesa', 'jersey', 'simental', 'charoles', 'limousin', 'devon', 'shorthorn', 'caracu', 'senepol'],
        self::CRUZADAS => ['girolando', 'brangus', 'braford', 'canchim', 'santa gertrudis', 'montana', 'puruna', 'simbrasil', 'bonsmara'],
    ];

    /** Todo nome com uma destas palavras é cruzado. */
    private const MARCA_DE_CRUZADA = '/meio[- ]sangue|\bf1\b|cruzad[oa]|mestic[oa]/';

    public static function daRaca(?string $raca): int
    {
        $nome = Raca::normalizar($raca);
        if (preg_match(self::MARCA_DE_CRUZADA, $nome) === 1) {
            return self::CRUZADAS;
        }
        foreach (self::NOMES as $dias => $nomes) {
            if (in_array($nome, $nomes, true)) {
                return $dias;
            }
        }

        return self::OUTRAS;
    }
}
