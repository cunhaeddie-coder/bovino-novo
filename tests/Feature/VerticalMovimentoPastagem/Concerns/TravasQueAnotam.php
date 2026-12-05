<?php

namespace Tests\Feature\VerticalMovimentoPastagem\Concerns;

use App\Models\Lote;
use App\Models\MovimentoPastagem;
use App\Services\Travas;
use Illuminate\Support\Collection;

/**
 * A espiã da DAp15 (PG16a): a `Travas` de verdade, que anota "trava:<método>"
 * antes de cada trava e "fim" depois, na mesma lista onde o teste põe o SQL de
 * fora das travas (`DB::listen` só anota quando `$dentro` é falso). Assim a
 * lista mostra a ordem real: travas, gravações e leituras comuns.
 */
class TravasQueAnotam extends Travas
{
    /** @var array<int, string> */
    public array $lista = [];

    public bool $dentro = false;

    public function lote(int $fazendaId, int $loteId): ?Lote
    {
        return $this->anotando('lote', fn () => parent::lote($fazendaId, $loteId));
    }

    public function idsDoLote(int $loteId): array
    {
        return $this->anotando('idsDoLote', fn () => parent::idsDoLote($loteId));
    }

    public function animais(array $ids): Collection
    {
        return $this->anotando('animais', fn () => parent::animais($ids));
    }

    public function piquetes(array $ids): Collection
    {
        return $this->anotando('piquetes', fn () => parent::piquetes($ids));
    }

    public function movimento(int $id): ?MovimentoPastagem
    {
        return $this->anotando('movimento', fn () => parent::movimento($id));
    }

    private function anotando(string $metodo, callable $trava): mixed
    {
        $this->lista[] = "trava:{$metodo}";
        $this->dentro = true;
        try {
            return $trava();
        } finally {
            $this->dentro = false;
            $this->lista[] = 'fim';
        }
    }
}
