<?php

namespace App\Mail;

use App\Models\Fazenda;
use App\Models\OrdemFrete;
use App\Support\LinkDoSite;
use App\Support\ResumoDoFrete;

/** FM2 = A: o motorista contratado sabe que a contratação foi desfeita. */
class ContratacaoDesfeita extends EmailDaConta
{
    public function __construct(OrdemFrete $ordem, Fazenda $fazenda)
    {
        parent::__construct(
            'Contratação do frete desfeita',
            ['A '.$fazenda->nomeNaFrase().' desfez a contratação do frete de '.ResumoDoFrete::frase($ordem).', de '.ResumoDoFrete::dia($ordem->data_desejada).'. O frete não vale mais.'],
            LinkDoSite::pagina('/motorista'),
            'Ver os fretes abertos',
        );
    }
}
