<?php

namespace App\Exceptions;

use DomainException;

/**
 * A pergunta da API (DPA4): o parto cai de 240 a 329 dias de outro parto da mesma mãe e só grava com a confirmação de quem
 * lança. A frase (F4) vai em `mensagem`, e o dia do parto vizinho em `pergunta.parto_vizinho` (AAAA-MM-DD), que o reenvio devolve
 * em `confirma_intervalo_com`. O `bootstrap/app.php` a devolve como 422 `{mensagem, codigo, pergunta}`; não grava nada.
 */
class PedeConfirmacao extends DomainException
{
    public const CODIGO = 'parto_pede_confirmacao';

    public function __construct(string $mensagem, public readonly string $partoVizinho)
    {
        parent::__construct($mensagem);
    }
}
