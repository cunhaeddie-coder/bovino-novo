<?php

namespace App\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use LogicException;

/**
 * DA5b: o RateLimiter do Laravel perde somas na abertura da janela (o `put` depois do `increment`).
 * Esta versão soma sem o `put`, devolve o valor do `increment` atômico do cache em banco e nunca
 * deixa saldo negativo. Só aceita cache em banco ou `array`: com Redis, somar numa chave vencida
 * cria a chave sem prazo, e o `put` do Laravel existe para isso. Se o cache sair do banco, rever a DA5b.
 */
class ContagemAtomica extends RateLimiter
{
    public function __construct(Repository $cache)
    {
        $loja = $cache->getStore();

        if (! $loja instanceof DatabaseStore && ! $loja instanceof ArrayStore) {
            throw new LogicException('ContagemAtomica só funciona com cache em banco ou array: rever a DA5b.');
        }

        parent::__construct($cache);
    }

    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->cleanRateLimiterKey($key);

        $this->cache->add($key.':timer', $this->availableAt($decaySeconds), $decaySeconds);

        // A chave pode vencer e ser apagada entre o `add` e o `increment` (devolve false): repete uma vez.
        for ($i = 0; $i < 2; $i++) {
            $this->cache->add($key, 0, $decaySeconds);
            $soma = $this->cache->increment($key, $amount);

            if ($soma !== false) {
                return (int) $soma;
            }
        }

        // Falha fechada: conta como acima de qualquer limite.
        return PHP_INT_MAX;
    }

    public function decrement($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->cleanRateLimiterKey($key);

        if ((int) $this->cache->get($key, 0) <= 0) {
            return 0;
        }

        $soma = $this->cache->decrement($key, $amount);

        if ($soma === false) {
            return 0;
        }

        if ($soma < 0) {
            $this->cache->increment($key, -$soma);

            return 0;
        }

        return (int) $soma;
    }
}
