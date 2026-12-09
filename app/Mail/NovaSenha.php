<?php

namespace App\Mail;

use App\Models\Usuario;

/** DA11: o link do "Esqueci minha senha". Vale 1 hora e serve uma vez só. */
class NovaSenha extends EmailDaConta
{
    public function __construct(Usuario $usuario, string $link)
    {
        parent::__construct(
            'Crie uma senha nova no Bovino',
            [
                'Olá, '.self::primeiroNome($usuario).'. Recebemos um pedido para criar uma senha nova para a sua conta. '
                    .'O link vale por '.self::horas((int) config('bovino.links.nova_senha_horas')).' e serve uma vez só.',
                'Se você não pediu, ignore este e-mail: a sua senha continua a mesma.',
            ],
            $link,
            'Criar senha nova',
        );
    }
}
