<?php

namespace App\Mail;

use App\Support\LinkDoSite;

/** SV1: a verificação suspensa pela equipe Bovino. */
class VerificacaoSuspensa extends EmailDaConta
{
    public function __construct(int $titularId, string $nome, string $motivoDaSuspensao)
    {
        parent::__construct(
            'Sua verificação foi suspensa',
            ["A verificação de {$nome} foi suspensa pela equipe Bovino. Motivo: {$motivoDaSuspensao}. Os anúncios das fazendas deste titular saíram do ar. Para resolver, fale com o suporte."],
            LinkDoSite::pagina("/titular?titular={$titularId}"),
            'Ver o titular',
        );
    }
}
