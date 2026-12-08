<?php

namespace Tests\Feature\Operacao;

use App\Support\HojeDaFazenda;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** DAr12: o dia da fazenda de um instante gravado em UTC, só por `HojeDaFazenda::diaDe()`. */
class DiaDeUmInstanteTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07'],
            'madrugada' => ['2026-12-08 03:30:00', '2026-12-08'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08'],
        ];
    }

    #[DataProvider('relogios')]
    public function test_um_carbon_em_utc_cai_no_dia_da_fazenda(string $instante, string $dia): void
    {
        Carbon::setTestNow(Carbon::parse($instante, 'UTC'));

        $this->assertSame($dia, HojeDaFazenda::diaDe(Carbon::parse($instante, 'UTC')));
    }

    #[DataProvider('relogios')]
    public function test_a_string_crua_do_banco_e_lida_como_utc(string $instante, string $dia): void
    {
        Carbon::setTestNow(Carbon::parse($instante, 'UTC'));

        $this->assertSame($dia, HojeDaFazenda::diaDe($instante));
    }

    public function test_o_carbon_recebido_nao_muda_de_fuso(): void
    {
        $instante = Carbon::parse('2026-12-08 02:30:00', 'UTC');

        HojeDaFazenda::diaDe($instante);

        $this->assertSame('UTC', $instante->timezoneName);
        $this->assertSame('2026-12-08 02:30:00', $instante->format('Y-m-d H:i:s'));
    }

    public function test_o_fuso_vem_da_configuracao(): void
    {
        config(['app.fuso_da_fazenda' => 'America/Manaus']);

        $this->assertSame('2026-12-07', HojeDaFazenda::diaDe('2026-12-08 03:30:00'));
    }
}
