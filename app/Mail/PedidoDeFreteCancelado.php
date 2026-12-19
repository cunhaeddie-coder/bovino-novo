<?php

namespace App\Mail;

use App\Models\OrdemFrete;
use App\Support\LinkDoSite;
use App\Support\ResumoDoFrete;

/** Desenho 17: o pedido cancelado pela fazenda, para cada motorista que tinha lance pendente. */
class PedidoDeFreteCancelado extends EmailDaConta
{
    public function __construct(OrdemFrete $ordem)
    {
        parent::__construct(
            'Pedido de frete cancelado',
            ['O pedido de '.ResumoDoFrete::frase($ordem).' foi cancelado pela fazenda. O seu lance não vale mais.'],
            LinkDoSite::pagina('/motorista'),
            'Ver os fretes abertos',
        );
    }
}
