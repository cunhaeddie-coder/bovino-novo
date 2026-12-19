<?php

namespace App\Mail;

use App\Models\OrdemFrete;
use App\Models\PropostaFrete;
use App\Support\LinkDoSite;
use App\Support\ResumoDoFrete;

/** FM6 = A: o lance de quem não foi escolhido, porque a fazenda contratou outro motorista. */
class LanceNaoEscolhido extends EmailDaConta
{
    public function __construct(PropostaFrete $lance, OrdemFrete $ordem)
    {
        parent::__construct(
            'Outro motorista foi contratado',
            ['O pedido de '.ResumoDoFrete::frase($ordem).' foi fechado com outro motorista. O seu lance de '.ResumoDoFrete::dinheiro($lance->valor_proposto).' não vale mais.'],
            LinkDoSite::pagina('/motorista'),
            'Ver os fretes abertos',
        );
    }
}
