<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

// Mesma proteção de CompraInsumoBuilder: o guard de evento do modelo não
// intercepta update e delete em massa pelo query builder.
class CompraInsumoDesfeitaBuilder extends Builder
{
    public function update(array $values)
    {
        throw new LogicException('Compra de Insumo desfeita é um fato: não se altera (bloqueado a nível de query builder).');
    }

    public function delete()
    {
        throw new LogicException('Compra de Insumo desfeita é um fato: não se apaga (bloqueado a nível de query builder).');
    }
}
