<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

// O guard de evento do modelo não intercepta update e delete em massa pelo
// query builder: os fatos da pastagem e os históricos fecham também por aqui.
class FatoImutavelBuilder extends Builder
{
    public function update(array $values)
    {
        throw new LogicException('Este registro é um fato: não se altera (bloqueado a nível de query builder).');
    }

    public function delete()
    {
        throw new LogicException('Este registro é um fato: não se apaga (bloqueado a nível de query builder).');
    }
}
