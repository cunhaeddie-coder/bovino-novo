<?php

namespace Tests\Feature\Operacao;

use App\Models\Fazenda;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\TestCase;

/** DAr12/DAr13: o dia da fazenda de um instante gravado em UTC, só por `HojeDaFazenda::de($fazenda)->diaDe()`. */
class DiaDeUmInstanteTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;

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

    private function goias(): Fazenda
    {
        return Fazenda::create(['nome' => 'Goiás', 'estado' => 'GO']);
    }

    #[DataProvider('relogios')]
    public function test_um_carbon_em_utc_cai_no_dia_da_fazenda(string $instante, string $dia): void
    {
        Carbon::setTestNow(Carbon::parse($instante, 'UTC'));

        $this->assertSame($dia, HojeDaFazenda::de($this->goias())->diaDe(Carbon::parse($instante, 'UTC')));
    }

    #[DataProvider('relogios')]
    public function test_a_string_crua_do_banco_e_lida_como_utc(string $instante, string $dia): void
    {
        Carbon::setTestNow(Carbon::parse($instante, 'UTC'));

        $this->assertSame($dia, HojeDaFazenda::de($this->goias())->diaDe($instante));
    }

    public function test_o_carbon_recebido_nao_muda_de_fuso(): void
    {
        $instante = Carbon::parse('2026-12-08 02:30:00', 'UTC');

        HojeDaFazenda::de($this->goias())->diaDe($instante);

        $this->assertSame('UTC', $instante->timezoneName);
        $this->assertSame('2026-12-08 02:30:00', $instante->format('Y-m-d H:i:s'));
    }

    #[DataProvider('osQuatroRelogios')]
    public function test_o_horario_vem_da_fazenda(string $relogio, string $goias, string $ms, string $acre): void
    {
        $f = $this->tresFazendas();
        Carbon::setTestNow(Carbon::parse($relogio, 'UTC'));

        foreach ([[$f['goias'], $goias, 'America/Sao_Paulo'], [$f['ms'], $ms, 'America/Campo_Grande'], [$f['acre'], $acre, 'America/Rio_Branco']] as [$fazenda, $dia, $fuso]) {
            $hoje = HojeDaFazenda::de($fazenda);
            $this->assertSame($fuso, $hoje->fuso());
            $this->assertSame($dia, $hoje->data());
            $this->assertSame($dia, $hoje->diaDe($relogio));
            $this->assertSame($dia, substr($hoje->agora(), 0, 10));
            $this->assertSame($dia, $hoje->dia()->format('Y-m-d'));
            $this->assertSame('UTC', $hoje->dia()->timezoneName);
        }
    }

    public function test_a_hora_de_parede_de_cada_fazenda_e_a_dela(): void
    {
        $f = $this->tresFazendas();
        Carbon::setTestNow(Carbon::parse('2026-12-08 03:30:00', 'UTC'));

        $this->assertSame('2026-12-08 00:30:00', HojeDaFazenda::de($f['goias'])->agora());
        $this->assertSame('2026-12-07 23:30:00', HojeDaFazenda::de($f['ms'])->agora());
        $this->assertSame('2026-12-07 22:30:00', HojeDaFazenda::de($f['acre'])->agora());
    }

    public function test_o_de_com_o_id_e_com_o_modelo_dao_o_mesmo(): void
    {
        $f = $this->tresFazendas();
        Carbon::setTestNow(Carbon::parse('2026-12-08 04:30:00', 'UTC'));

        foreach (['goias', 'ms', 'acre'] as $chave) {
            $this->assertSame(HojeDaFazenda::de($f[$chave])->fuso(), HojeDaFazenda::de($f[$chave]->id)->fuso());
            $this->assertSame(HojeDaFazenda::de($f[$chave])->agora(), HojeDaFazenda::de($f[$chave]->id)->agora());
        }
    }

    public function test_fazenda_que_nao_existe_recusa(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Fazenda não encontrada.');

        HojeDaFazenda::de(999999);
    }
}
