<?php

namespace App\Mail;

use App\Models\Usuario;

/** DA11: confirmar o e-mail da conta (cadastro e Minha conta). O link vale 48 horas. */
class ConfirmeSeuEmail extends EmailDaConta
{
    public function __construct(Usuario $usuario, string $link)
    {
        parent::__construct(
            'Confirme o seu e-mail no Bovino',
            [
                'Olá, '.self::primeiroNome($usuario).'. Confirme que este e-mail é seu para usar a sua conta no Bovino. '
                    .'O link vale por '.self::horas((int) config('bovino.links.confirmar_email_horas')).'.',
                'Se você não criou uma conta no Bovino, ignore este e-mail: nada acontece sem a confirmação.',
            ],
            $link,
            'Confirmar e-mail',
        );
    }
}
