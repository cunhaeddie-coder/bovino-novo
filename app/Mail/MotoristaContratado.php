<?php

namespace App\Mail;

use App\Models\Fazenda;
use App\Models\OrdemFrete;
use App\Support\LinkDoSite;
use App\Support\ResumoDoFrete;

/** Desenho 17 e FM3 = A: o pedido, o valor, o nome da fazenda, o lugar do embarque e o telefone de contato. */
class MotoristaContratado extends EmailDaConta
{
    public function __construct(OrdemFrete $ordem, Fazenda $fazenda)
    {
        $paragrafos = [
            'A '.$fazenda->nomeNaFrase().' contratou você para levar '.ResumoDoFrete::frase($ordem).' em '.ResumoDoFrete::dia($ordem->data_desejada).', por '.ResumoDoFrete::dinheiro($ordem->valor_frete).'.',
        ];
        if ($ordem->destino_nome !== null) {
            $paragrafos[] = "Destino: {$ordem->destino_nome}.";
        }
        if ($ordem->embarque !== null) {
            $paragrafos[] = "Onde embarcar: {$ordem->embarque}.";
        }
        if ($ordem->telefone_contato !== null) {
            $paragrafos[] = 'Telefone para falar com a fazenda: '.ResumoDoFrete::telefone($ordem->telefone_contato).'.';
        }

        parent::__construct('Você foi contratado para um frete', $paragrafos, LinkDoSite::pagina('/motorista'), 'Ver o frete');
    }
}
