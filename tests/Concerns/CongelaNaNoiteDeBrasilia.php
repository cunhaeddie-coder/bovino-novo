<?php

namespace Tests\Concerns;

use Illuminate\Support\Carbon;

/**
 * Prova permanente de que o teste usa o dia da fazenda (`HojeDaFazenda`) e não o de UTC
 * (DAr9, 08/12/2026). Congela o relógio às 02:30 UTC de 08/12, que são 23h30 de 07/12 em
 * Brasília: o dia de UTC (08) e o da fazenda (07) divergem. Um teste que monte ou compare "hoje"
 * com `now()->toDateString()` falha aqui a qualquer hora em que a CI rode, não só à noite.
 * O Laravel chama `setUpCongelaNaNoiteDeBrasilia()` sozinho ao preparar o teste.
 */
trait CongelaNaNoiteDeBrasilia
{
    protected function setUpCongelaNaNoiteDeBrasilia(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 02:30:00', 'UTC'));
    }
}
