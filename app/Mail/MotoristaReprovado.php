<?php

namespace App\Mail;

use App\Support\LinkDoSite;

/** FM6 = A: o cadastro que a equipe Bovino não aprovou, com o motivo. */
class MotoristaReprovado extends EmailDaConta
{
    public function __construct(string $motivo)
    {
        $motivo = rtrim($motivo);
        if (preg_match('/[.!?]$/u', $motivo) !== 1) {
            $motivo .= '.';
        }

        parent::__construct(
            'Seu cadastro de motorista não foi aprovado',
            ["A equipe Bovino não aprovou o seu cadastro de motorista. Motivo: {$motivo} Corrija o cadastro no Bovino, e ele volta para análise."],
            LinkDoSite::pagina('/motorista'),
            'Corrigir o cadastro',
        );
    }
}
