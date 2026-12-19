<?php

namespace App\Mail;

use App\Support\LinkDoSite;

/** Desenho 17: o cadastro aprovado pela equipe Bovino. */
class MotoristaAprovado extends EmailDaConta
{
    public function __construct()
    {
        parent::__construct(
            'Seu cadastro de motorista foi aprovado',
            ['Você já pode ver os fretes abertos e dar lances no Bovino.'],
            LinkDoSite::pagina('/motorista'),
            'Ver os fretes abertos',
        );
    }
}
