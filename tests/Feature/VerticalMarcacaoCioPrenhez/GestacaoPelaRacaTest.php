<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\ConfirmacaoPrenhez;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\MarcacaoCioService;
use App\Support\Rebanho\DiasDeGestacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/** E5-A2.12 (PA9, TA3): o parto previsto pela raça da vaca; a previsão já gravada não muda. */
class GestacaoPelaRacaTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-20 15:00:00');
        $this->prepararFazenda();
    }

    private function exameDaVaca(?string $raca, string $chave): ConfirmacaoPrenhez
    {
        $vaca = $this->animal(['raca' => $raca])->id;
        $rufiao = $this->animal(['sexo' => 'macho', 'funcao_reprodutiva' => 'rufiao'])->id;
        app(MarcacaoCioService::class)->registrar($this->bruno, $this->fazenda, $vaca, $rufiao, '2027-01-10 06:00:00', "cio-{$chave}");

        return app(ConfirmacaoPrenhezService::class)->registrar($this->bruno, $this->fazenda, $vaca, 'positivo', 'toque', '2027-02-15', "exame-{$chave}")['confirmacao']->fresh();
    }

    /** @return array<string, array{?string, string}> */
    public static function previsoes(): array
    {
        return [
            'Nelore, 292' => ['Nelore', '2027-10-29'],
            'Angus, 282' => ['Angus', '2027-10-19'],
            'Girolando, 286' => ['Girolando', '2027-10-23'],
            'sem raça, 285' => [null, '2027-10-22'],
        ];
    }

    #[DataProvider('previsoes')]
    public function test_o_parto_previsto_segue_a_raca(?string $raca, string $parto): void
    {
        $this->assertSame($parto, $this->exameDaVaca($raca, 'a')->data_parto_estimada->toDateString());
    }

    public function test_a_previsao_gravada_nao_muda_quando_a_raca_muda(): void
    {
        $exame = $this->exameDaVaca('Nelore', 'b');
        $exame->vaca->update(['raca' => 'Angus']);

        $this->assertSame('2027-10-29', $exame->fresh()->data_parto_estimada->toDateString());
    }

    public function test_os_nomes_sem_maiuscula_e_acento_e_as_marcas_de_cruzada(): void
    {
        $this->assertSame(292, DiasDeGestacao::daRaca('  GUZERÁ '));
        $this->assertSame(282, DiasDeGestacao::daRaca('Holandês'));
        $this->assertSame(286, DiasDeGestacao::daRaca('Nelore F1'));
        $this->assertSame(286, DiasDeGestacao::daRaca('Mestiça'));
        $this->assertSame(286, DiasDeGestacao::daRaca('Meio-sangue Angus'));
        $this->assertSame(286, DiasDeGestacao::daRaca('Meio Sangue  Angus'));
        $this->assertSame(285, DiasDeGestacao::daRaca('Raça da casa'));
    }
}
