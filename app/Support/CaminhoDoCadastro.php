<?php

namespace App\Support;

/**
 * A escolha do "Como você vai usar o Bovino?" (CC1, DQ23). Ela viaja só no link de confirmação, na consulta, e não se
 * grava na conta. Lista fechada; o valor de fora é ignorado, nunca recusado, para a resposta não mudar (M16).
 * Só o `motorista` muda o link: `fazenda` e a falta do campo dão o link de sempre.
 */
class CaminhoDoCadastro
{
    public const FAZENDA = 'fazenda';

    public const MOTORISTA = 'motorista';

    public const VALORES = [self::FAZENDA, self::MOTORISTA];

    public static function de(mixed $valor): ?string
    {
        return in_array($valor, self::VALORES, true) ? $valor : null;
    }

    /** O caminho do site no e-mail de confirmação, para o `LinkDoSite::para`. */
    public static function doLinkDeConfirmacao(?string $caminho): string
    {
        return $caminho === self::MOTORISTA ? '/confirmar-email?caminho='.self::MOTORISTA : '/confirmar-email';
    }
}
