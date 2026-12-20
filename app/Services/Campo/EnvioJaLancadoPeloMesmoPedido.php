<?php

namespace App\Services\Campo;

use DomainException;

/**
 * O "Lançar como…" que perdeu a corrida da trava do envio e achou o envio já lançado pela mesma pessoa, com o fato do mesmo tipo (LA1).
 * É uma DomainException (a frase de hoje) para que, se quem chama não o reconhecer pela chave do pedido, a recusa continue a mesma.
 * Quem chama (fora da transação, já desfeita) confere a chave do pedido no fato e responde igual à primeira, com `reenvio_detectado`.
 */
class EnvioJaLancadoPeloMesmoPedido extends DomainException
{
    public function __construct(string $mensagem, public readonly int $fatoId)
    {
        parent::__construct($mensagem);
    }
}
