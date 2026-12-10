<?php

namespace App\Exceptions;

use DomainException;

/**
 * A recusa de acesso à fazenda (DA12), igual para a fazenda que não existe, a de outra pessoa, a apagada, a de quem foi
 * tirado e o gerente numa ação de dono. Sem número de fazenda: quem pede não descobre o que existe. O desenho (422 com o
 * `codigo`) está em `bootstrap/app.php`.
 */
class FazendaNaoEncontrada extends DomainException
{
    public const MENSAGEM = 'Fazenda não encontrada.';

    public const CODIGO = 'fazenda_nao_encontrada';

    public function __construct()
    {
        parent::__construct(self::MENSAGEM);
    }
}
