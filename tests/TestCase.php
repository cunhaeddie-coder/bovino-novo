<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Para provar que os testes não dependem da hora em que rodam (o dia de UTC e o da
        // fazenda divergem entre 21h e 24h de Brasília): `TESTE_RELOGIO="2026-12-08 02:30:00"
        // vendor/bin/phpunit` congela o relógio (UTC) nessa hora. Sem a variável, o relógio é o real.
        if (($relogio = getenv('TESTE_RELOGIO')) && ! ($this->usaTempoReal ?? false)) {
            $this->travelTo(Carbon::parse($relogio, 'UTC'));
        }
    }
}
