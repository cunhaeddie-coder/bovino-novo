<?php

namespace App\Mail;

use App\Models\Usuario;

/** DA11: vai ao e-mail NOVO. O de entrar só muda depois do link (24 horas). */
class ConfirmeEmailNovo extends EmailDaConta
{
    public function __construct(Usuario $usuario, string $link)
    {
        parent::__construct(
            'Confirme o seu e-mail novo no Bovino',
            [
                'Olá, '.self::primeiroNome($usuario).'. Você pediu para entrar no Bovino com este e-mail, no lugar de '
                    .self::mascarar((string) $usuario->email).'. Confirme que ele é seu. '
                    .'O link vale por '.self::horas((int) config('bovino.links.troca_email_horas')).'; até lá, você continua entrando com o e-mail antigo.',
                'Se você não pediu, ignore este e-mail.',
            ],
            $link,
            'Confirmar e-mail novo',
        );
    }
}
