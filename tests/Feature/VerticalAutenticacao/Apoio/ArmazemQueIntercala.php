<?php

namespace Tests\Feature\VerticalAutenticacao\Apoio;

use Illuminate\Cache\ArrayStore;

/**
 * Cache de teste: quando armado, faz uma vez a soma de "outro processo" numa chave dada,
 * logo depois do primeiro `increment` que devolve 1 ou logo depois da primeira leitura (`get`,
 * que devolve o valor de antes da soma).
 */
class ArmazemQueIntercala extends ArrayStore
{
    public const DEPOIS_DO_INCREMENTO = 'increment';

    public const DEPOIS_DA_LEITURA = 'get';

    private ?string $chave = null;

    private ?string $ponto = null;

    private bool $dentroDoIncrement = false;

    private bool $somando = false;

    public function armar(string $chave, string $ponto): void
    {
        $this->chave = $chave;
        $this->ponto = $ponto;
    }

    public function increment($key, $value = 1)
    {
        if ($this->somando) {
            return parent::increment($key, $value);
        }

        $this->dentroDoIncrement = true;
        try {
            $resultado = parent::increment($key, $value);
        } finally {
            $this->dentroDoIncrement = false;
        }

        if ($this->ponto === self::DEPOIS_DO_INCREMENTO && $key === $this->chave && $resultado === 1) {
            $this->somaAlheia();
        }

        return $resultado;
    }

    public function get($key)
    {
        $valor = parent::get($key);

        if ($this->ponto === self::DEPOIS_DA_LEITURA && ! $this->dentroDoIncrement && ! $this->somando && $key === $this->chave) {
            $this->somaAlheia();
        }

        return $valor;
    }

    private function somaAlheia(): void
    {
        $this->ponto = null;
        $this->somando = true;
        try {
            parent::increment($this->chave, 1);
        } finally {
            $this->somando = false;
        }
    }
}
