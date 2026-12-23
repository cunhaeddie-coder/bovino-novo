<?php

namespace App\Support;

use Illuminate\Support\Str;

/** O nome da raça para comparar (DQ18): sem diferença de maiúscula, de acento e de espaço sobrando. */
final class Raca
{
    public static function normalizar(?string $raca): string
    {
        return Str::lower(Str::ascii(trim((string) preg_replace('/\s+/u', ' ', (string) $raca))));
    }
}
