<?php

namespace App\Support;

/** O e-mail como o banco o guarda: minúsculas, sem espaço nas pontas, e só se for um e-mail. */
class EnderecoDeEmail
{
    public static function normalizar(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $email = mb_strtolower(trim($valor));

        return mb_strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
