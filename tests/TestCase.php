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
            $this->relogioDoTeste = Carbon::parse($relogio, 'UTC');
            $this->travelTo($this->relogioDoTeste);
        }
    }

    /** A hora congelada do TESTE_RELOGIO, ou null com o relógio real. */
    protected ?Carbon $relogioDoTeste = null;

    /**
     * Volta à hora em que o teste começou. Com o TESTE_RELOGIO, volta à hora congelada,
     * nunca à real: o token criado no setUp nasce na hora congelada e vence em 7 dias
     * (sanctum.expiration), e o `travelBack()` levaria à hora real, dias depois, e o token
     * pareceria vencido (401 na CI a partir de 15/12/2026, uma semana depois de 08/12).
     */
    protected function voltarAoRelogioDoTeste(): void
    {
        if ($this->relogioDoTeste !== null) {
            $this->travelTo($this->relogioDoTeste);

            return;
        }

        $this->travelBack();
    }
}
