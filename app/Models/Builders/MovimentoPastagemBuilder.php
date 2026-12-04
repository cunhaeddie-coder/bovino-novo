<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

// O movimento só muda para marcar o desfeito (DAp3): em massa, só essas duas
// colunas (e o updated_at) e só em quem ainda não foi desfeito.
class MovimentoPastagemBuilder extends Builder
{
    public function update(array $values)
    {
        $permitidas = ['desfeito_em', 'desfeito_por', 'updated_at'];
        if (array_diff(array_keys($values), $permitidas) !== [] || ! isset($values['desfeito_em'], $values['desfeito_por'])) {
            throw new LogicException('Movimento de pastagem só muda para marcar o desfeito (bloqueado a nível de query builder).');
        }

        return $this->whereNull('desfeito_em')->toBase()->update($this->addUpdatedAtColumn($values));
    }

    public function delete()
    {
        throw new LogicException('Movimento de pastagem é um fato: não se apaga (bloqueado a nível de query builder).');
    }
}
