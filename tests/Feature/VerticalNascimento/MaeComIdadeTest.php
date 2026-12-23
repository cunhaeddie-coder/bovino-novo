<?php

namespace Tests\Feature\VerticalNascimento;

use App\Models\Animal;
use App\Services\CorrecaoCadastroService;
use App\Services\NascimentoService;
use App\Services\Rebanho\InformarIdadeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/** E5-A2.12 (PA4): a fêmea com menos de 15 meses no dia do parto não é mãe, no Nascimento e na correção da mãe. */
class MaeComIdadeTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-12-20 15:00:00');
        $this->prepararFazenda();
    }

    private function novilha(string $nascida): Animal
    {
        return $this->animal(['categoria' => 'jovem', 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $nascida]);
    }

    private function parir(int $mae, string $chave): array
    {
        return app(NascimentoService::class)->registrar($this->bruno, $this->fazenda, [['mae_id' => $mae, 'sexo' => 'macho']], '2027-12-20', $chave);
    }

    public function test_com_11_meses_no_parto_e_recusada_com_a_frase(): void
    {
        $mae = $this->novilha('2027-01-10')->id;

        $this->recusado(fn () => $this->parir($mae, 'a'), "A novilha nº {$mae} não pode ser a mãe: tinha 11 meses em 20/12/2027. Uma vaca pare com 15 meses ou mais.");
        $this->assertSame(1, Animal::count());
    }

    public function test_14_meses_recusa_e_15_passa(): void
    {
        $quase = $this->novilha('2026-09-21')->id;
        $certa = $this->novilha('2026-09-20')->id;

        $this->recusado(fn () => $this->parir($quase, 'b'));
        $this->assertFalse($this->parir($certa, 'c')['reenvio_detectado']);
    }

    public function test_a_idade_estimada_diz_cerca_de_e_sem_idade_vale_so_a_categoria(): void
    {
        $informada = $this->animal(['categoria' => 'jovem'])->id;
        app(InformarIdadeService::class)->informar($this->bruno, $this->fazenda, [$informada], 12, 'idade-12');
        $semIdade = $this->animal(['categoria' => 'jovem'])->id;

        $this->recusado(fn () => $this->parir($informada, 'd'), "A novilha nº {$informada} não pode ser a mãe: tinha cerca de 12 meses (idade estimada) em 20/12/2027. Uma vaca pare com 15 meses ou mais.");
        $this->assertFalse($this->parir($semIdade, 'e')['reenvio_detectado']);
    }

    public function test_a_correcao_da_mae_usa_o_dia_do_parto_da_cria(): void
    {
        $cria = $this->animal(['categoria' => 'bezerro', 'sexo' => 'macho', 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => '2027-06-10', 'custo_aquisicao' => 0])->id;
        // Hoje ela tem 20 meses; no parto, em 10/06/2027, tinha 14.
        $mae = $this->novilha('2026-04-01')->id;

        $this->recusado(
            fn () => app(CorrecaoCadastroService::class)->corrigir($this->bruno, $this->fazenda, $cria, ['mae_id' => $mae], null, 'mae-1'),
            "A novilha nº {$mae} não pode ser a mãe: tinha 14 meses em 10/06/2027. Uma vaca pare com 15 meses ou mais.",
        );
        $this->assertNull(Animal::findOrFail($cria)->mae_id);
    }
}
