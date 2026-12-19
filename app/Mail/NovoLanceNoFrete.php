<?php

namespace App\Mail;

use App\Models\OrdemFrete;
use App\Models\PropostaFrete;
use App\Support\LinkDoSite;
use App\Support\ResumoDoFrete;

/** Desenho 17, FM5 = A: vai a quem pediu o frete (ou aos donos, se quem pediu saiu da equipe). */
class NovoLanceNoFrete extends EmailDaConta
{
    public function __construct(PropostaFrete $lance, OrdemFrete $ordem, string $nomeDoMotorista)
    {
        parent::__construct(
            'Novo lance no seu pedido de frete',
            ["{$nomeDoMotorista} ofereceu ".ResumoDoFrete::dinheiro($lance->valor_proposto).' para levar '.ResumoDoFrete::frase($ordem).' em '.ResumoDoFrete::dia($ordem->data_desejada).'. Veja os lances e contrate no Bovino.'],
            LinkDoSite::pagina('/frete'),
            'Ver os lances',
        );
    }
}
