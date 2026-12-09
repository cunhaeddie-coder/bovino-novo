<?php

namespace App\Mail;

use App\Models\Usuario;
use App\Support\LinkDoSite;
use DateTimeInterface;

/** DA11: avisa a troca de senha (pela pessoa, pelo link ou pela agência). */
class SenhaAlterada extends EmailDaConta
{
    public function __construct(Usuario $usuario, DateTimeInterface $quando, bool $pelaAgencia = false)
    {
        $suporte = self::suporte();

        parent::__construct(
            'A senha da sua conta Bovino foi trocada',
            [
                'Olá, '.self::primeiroNome($usuario).'. A senha da sua conta foi trocada em '.self::quando($quando).'. '
                    .'Os outros aparelhos saíram da conta.'.($pelaAgencia ? ' A troca foi feita pela equipe Bovino.' : ''),
                'Se não foi você, crie uma senha nova agora e fale com o suporte'.($suporte ? ': '.$suporte.'.' : '.'),
            ],
            LinkDoSite::pagina('/esqueci-senha'),
            'Esqueci minha senha',
        );
    }
}
