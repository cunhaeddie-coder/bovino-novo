<?php

namespace App\Exceptions;

use DomainException;

/**
 * A pergunta da API. A do protocolo (PA8, `protocolo_pede_confirmacao`) leva a sua `pergunta` e volta com
 * `confirma_dias_do_parto`. A da desmama (DI3, `desmama_pede_confirmacao`) leva os bezerros abaixo da faixa e volta com
 * `confirma_desmama_cedo`. A do parto (DPA4): o parto cai de 240 a 329 dias de outro parto da mesma mãe e só grava com a confirmação de quem
 * lança. A frase (F4) vai em `mensagem`, e o dia do parto vizinho em `pergunta.parto_vizinho` (AAAA-MM-DD), que o reenvio devolve
 * em `confirma_intervalo_com`. O `bootstrap/app.php` a devolve como 422 `{mensagem, codigo, pergunta}`; não grava nada.
 */
class PedeConfirmacao extends DomainException
{
    public const CODIGO = 'parto_pede_confirmacao';

    public const CODIGO_DO_PROTOCOLO = 'protocolo_pede_confirmacao';

    public const CODIGO_DA_DESMAMA = 'desmama_pede_confirmacao';

    public readonly array $pergunta;

    public function __construct(string $mensagem, public readonly ?string $partoVizinho, public readonly string $codigo = self::CODIGO, ?array $pergunta = null)
    {
        parent::__construct($mensagem);
        $this->pergunta = $pergunta ?? ['parto_vizinho' => $partoVizinho];
    }
}
