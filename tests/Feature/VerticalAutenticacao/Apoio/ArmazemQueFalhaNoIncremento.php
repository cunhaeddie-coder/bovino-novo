<?php

namespace Tests\Feature\VerticalAutenticacao\Apoio;

use Illuminate\Cache\ArrayStore;

/**
 * Cache de teste: o `increment` da chave dada devolve `false` (a chave venceu entre o `add` e o `increment`)
 * nas primeiras `$falhas` vezes; depois soma de verdade. `chamadas` conta os `increment` da chave.
 */
class ArmazemQueFalhaNoIncremento extends ArrayStore
{
    public int $chamadas = 0;

    public function __construct(private readonly string $chave, private int $falhas)
    {
        parent::__construct();
    }

    public function increment($key, $value = 1)
    {
        if ($key !== $this->chave) {
            return parent::increment($key, $value);
        }

        $this->chamadas++;
        if ($this->falhas > 0) {
            $this->falhas--;

            return false;
        }

        return parent::increment($key, $value);
    }
}
