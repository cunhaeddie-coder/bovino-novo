<?php

namespace Tests\Feature\VerticalProtocoloReprodutivo;

use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\ProtocoloReprodutivo;
use App\Models\Titular;
use App\Services\NascimentoService;
use App\Services\TransferenciaFazendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/** E5-A2.12 (PA8): o aviso, sem travar, do protocolo que insemina antes dos dias da fazenda desde o parto. */
class DiasDoPartoTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 15:00:00');
        $this->prepararFazenda();
    }

    private function parida(string $dia): Animal
    {
        $vaca = $this->animal();
        app(NascimentoService::class)->registrar($this->bruno, $this->fazenda, [['mae_id' => $vaca->id, 'sexo' => 'macho']], $dia, "parto-{$vaca->id}");

        return $vaca;
    }

    /** @param  list<int>  $vacas */
    private function protocolo(array $vacas, string $inicio, string $chave, array $extra = []): TestResponse
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/protocolos-reprodutivos', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $vacas, 'data_inicio' => $inicio, 'chave_idempotencia' => $chave,
        ] + $extra);
    }

    public function test_aos_35_dias_pergunta_e_com_a_confirmacao_grava(): void
    {
        $vaca = $this->parida('2026-12-15')->id;

        $this->protocolo([$vaca], '2027-01-10', 'p-1')->assertStatus(422)
            ->assertJsonPath('mensagem', "A vaca nº {$vaca} pariu em 15/12/2026. Na inseminação, em 19/01/2027, serão 35 dias. O costume é esperar 45. Começar mesmo assim?")
            ->assertJsonPath('codigo', 'protocolo_pede_confirmacao')
            ->assertJsonPath('pergunta.animal_ids', [$vaca]);
        $this->assertSame(0, ProtocoloReprodutivo::count());

        $this->protocolo([$vaca], '2027-01-10', 'p-1', ['confirma_dias_do_parto' => true])->assertCreated();
        $this->protocolo([$vaca], '2027-01-10', 'p-1')->assertOk();
        $this->assertSame(1, ProtocoloReprodutivo::count());
    }

    public function test_aos_45_dias_nao_pergunta(): void
    {
        $vaca = $this->parida('2026-12-15')->id;

        $this->protocolo([$vaca], '2027-01-20', 'p-2')->assertCreated();
    }

    public function test_os_dias_sao_os_da_fazenda_e_a_frase_e_a_da_vaca_com_menos_dias(): void
    {
        ConfiguracaoFazenda::create(['fazenda_id' => $this->fazenda, 'dias_ate_inseminar' => 60]);
        $antes = $this->parida('2026-11-30')->id;
        $depois = $this->parida('2026-12-20')->id;
        $semParto = $this->animal()->id;

        $this->protocolo([$antes, $depois, $semParto], '2027-01-10', 'p-3')->assertStatus(422)
            ->assertJsonPath('mensagem', "A vaca nº {$depois} pariu em 20/12/2026. Na inseminação, em 19/01/2027, serão 30 dias. O costume é esperar 60. Começar mesmo assim?")
            ->assertJsonPath('pergunta.animal_ids', [$depois, $antes]);
    }

    public function test_no_empate_de_dias_a_frase_e_a_da_vaca_de_menor_numero(): void
    {
        $menor = $this->animal()->id;
        $maior = $this->animal()->id;
        // O parto da vaca de maior número é lançado primeiro, e ela vai primeiro no pedido: nada disso decide.
        foreach ([$maior, $menor] as $vaca) {
            app(NascimentoService::class)->registrar($this->bruno, $this->fazenda, [['mae_id' => $vaca, 'sexo' => 'femea']], '2026-12-18', "parto-{$vaca}");
        }
        $folgada = $this->parida('2026-12-10')->id;

        $this->protocolo([$folgada, $maior, $menor], '2027-01-10', 'p-4')->assertStatus(422)
            ->assertJsonPath('mensagem', "A vaca nº {$menor} pariu em 18/12/2026. Na inseminação, em 19/01/2027, serão 32 dias. O costume é esperar 45. Começar mesmo assim?")
            ->assertJsonPath('pergunta.animal_ids', [$menor, $maior, $folgada]);
        $this->assertSame(0, ProtocoloReprodutivo::count());
    }

    public function test_a_vaca_transferida_leva_o_parto_da_fazenda_de_origem(): void
    {
        $titular = Titular::create(['documento' => '52998224725', 'tipo_documento' => 'cpf'])->id;
        $destino = Fazenda::create(['nome' => 'Fazenda Lagoa Funda', 'titular_id' => $titular])->id;
        Fazenda::whereKey($this->fazenda)->update(['titular_id' => $titular]);
        Papel::create(['usuario_id' => $this->bruno, 'fazenda_id' => $destino, 'papel' => 'dono']);
        $vaca = $this->parida('2026-12-12')->id;
        app(TransferenciaFazendaService::class)->transferir($this->bruno, $this->fazenda, $destino, [$vaca], 'transfere-parida');
        $novo = (int) DB::table('transferencia_animal')->where('animal_origem_id', $vaca)->value('animal_destino_id');

        $this->fazenda = $destino;
        $this->protocolo([$novo], '2027-01-12', 'p-5')->assertStatus(422)
            ->assertJsonPath('mensagem', "A vaca nº {$novo} pariu em 12/12/2026. Na inseminação, em 21/01/2027, serão 40 dias. O costume é esperar 45. Começar mesmo assim?")
            ->assertJsonPath('codigo', 'protocolo_pede_confirmacao')
            ->assertJsonPath('pergunta.animal_ids', [$novo]);
        $this->assertSame(0, ProtocoloReprodutivo::count());
    }
}
