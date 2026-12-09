<?php

namespace App\Mail;

use App\Models\Usuario;
use DateTimeInterface;

/** DA11: vai ao endereço ANTIGO, depois da troca confirmada. Sem botão. */
class EmailTrocado extends EmailDaConta
{
    public function __construct(Usuario $usuario, string $emailNovo, DateTimeInterface $quando)
    {
        $suporte = self::suporte();

        parent::__construct(
            'O e-mail da sua conta Bovino foi trocado',
            [
                'Olá, '.self::primeiroNome($usuario).'. A partir de agora, a sua conta do Bovino entra com '.self::mascarar($emailNovo)
                    .', e não mais com este endereço. A troca foi confirmada em '.self::quando($quando).'.',
                'Se não foi você, fale com o suporte agora'.($suporte ? ': '.$suporte.'.' : '.'),
            ],
        );
    }
}
