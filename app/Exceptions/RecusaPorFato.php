<?php

namespace App\Exceptions;

use DomainException;

/**
 * A recusa de um desfazer porque um fato posterior o segura (DE5, LC6): a frase vai em `mensagem`
 * e o fato (`tipo`, `id`, `animal_id`, `data` em AAAA-MM-DD) vai ao lado, para a tela abrir o atalho.
 * O `bootstrap/app.php` a devolve como 422 `{mensagem, fato}`; fora disso é uma DomainException comum.
 */
class RecusaPorFato extends DomainException
{
    /** @param array{tipo: string, id: int, animal_id: ?int, data: string} $fato */
    public function __construct(string $mensagem, public readonly array $fato)
    {
        parent::__construct($mensagem);
    }
}
