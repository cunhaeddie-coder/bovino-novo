<?php

namespace Tests\Feature\VerticalRebanho;

use App\Models\Animal;
use App\Models\ConfiguracaoFazenda;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\Desfazer\DesfazerReclassificacaoService;
use App\Services\DesmamaService;
use App\Services\Rebanho\InformarIdadeService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Services\ReclassificacaoCategoriaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/** E5-A2.11 (CI1 a CI3, FCI1): "Passar para boi?", "Passar para touro?" e "Desmamar?" pela idade, na leitura das pendências. */
class SugestoesPelaIdadeTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-09-05 15:00:00');
        $this->prepararFazenda();
    }

    private function garrote(array $extra = [], string $nascido = '2025-09-05'): int
    {
        return $this->animal($extra + ['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $nascido])->id;
    }

    private function bezerro(string $nascido): int
    {
        return $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $nascido, 'custo_aquisicao' => 0])->id;
    }

    /** @return list<array{tipo: string, animal_ids: list<int>, frase: string}> */
    private function sugestoes(): array
    {
        return app(PendenciasDoRebanho::class)->ler($this->fazenda)['sugestoes_de_idade'];
    }

    public function test_os_garrotes_de_24_meses_aparecem_no_dia_e_o_futuro_touro_a_parte(): void
    {
        [$a, $b, $c] = [$this->garrote(), $this->garrote(), $this->garrote()];
        $touro = $this->garrote(['funcao_reprodutiva' => 'touro']);
        $this->garrote([], '2025-09-06');

        Carbon::setTestNow('2027-09-04 15:00:00');
        $this->assertSame([], $this->sugestoes());

        Carbon::setTestNow('2027-09-05 15:00:00');
        $this->assertSame([
            ['tipo' => 'boi', 'animal_ids' => [$a, $b, $c], 'frase' => '3 garrotes fizeram 24 meses. Passar para boi?'],
            ['tipo' => 'touro', 'animal_ids' => [$touro], 'frase' => "O garrote nº {$touro} (futuro touro) fez 24 meses. Passar para touro?"],
        ], $this->sugestoes());
    }

    public function test_depois_de_mudar_a_mao_e_desfazer_a_sugestao_nao_volta_e_a_mudanca_de_antes_da_idade_nao_conta(): void
    {
        $mudado = $this->garrote();
        $deAntes = $this->garrote();
        $mudancas = app(ReclassificacaoCategoriaService::class);
        $antiga = $mudancas->registrar($this->bruno, $this->fazenda, [$deAntes], 'adulto', 'r-0', '2027-03-01');
        $mudancas->registrar($this->bruno, $this->fazenda, [$deAntes], 'jovem', 'r-1', '2027-03-02');
        $nova = $mudancas->registrar($this->bruno, $this->fazenda, [$mudado], 'adulto', 'r-2', '2027-09-05');
        app(DesfazerReclassificacaoService::class)->desfazer($this->bruno, $this->fazenda, 'reclassificacao_categoria', $nova['reclassificacao']->id, 'd-1');

        $this->assertSame('jovem', Animal::findOrFail($mudado)->categoria);
        $this->assertSame([['tipo' => 'boi', 'animal_ids' => [$deAntes], 'frase' => "O garrote nº {$deAntes} fez 24 meses. Passar para boi?"]], $this->sugestoes());
    }

    public function test_o_bezerro_que_passou_da_faixa_aparece_em_desmamar_e_a_desmama_desfeita_nao_volta(): void
    {
        $onze = $this->bezerro('2026-10-05');
        $doze = $this->bezerro('2026-09-05');
        $this->bezerro('2026-11-05'); // 10 meses: ainda na faixa

        $this->assertSame([['tipo' => 'desmamar', 'animal_ids' => [$onze, $doze], 'frase' => '2 bezerros já passaram de 10 meses. Desmamar?']], $this->sugestoes());

        $desmama = app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$onze], '2027-09-05', 'des-1')['desmama'];
        app(DesfazerDesmamaService::class)->desfazer($this->bruno, $this->fazenda, $desmama->id, 'des-volta');

        $this->assertSame([['tipo' => 'desmamar', 'animal_ids' => [$doze], 'frase' => "O bezerro nº {$doze} já passou de 10 meses. Desmamar?"]], $this->sugestoes());
    }

    public function test_sem_idade_fica_de_fora_a_estimada_vale_e_os_meses_sao_os_da_fazenda(): void
    {
        $semIdade = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem'])->id;
        $informado = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem'])->id;
        app(InformarIdadeService::class)->informar($this->bruno, $this->fazenda, [$informado], 28, 'idade-28');

        $this->assertSame([['tipo' => 'boi', 'animal_ids' => [$informado], 'frase' => "O garrote nº {$informado} fez 24 meses. Passar para boi?"]], $this->sugestoes());

        ConfiguracaoFazenda::create(['fazenda_id' => $this->fazenda, 'boi_aos_meses' => 30]);
        $this->assertSame([], $this->sugestoes());
    }

    public function test_a_lista_de_animais_leva_as_sugestoes(): void
    {
        $this->garrote();

        $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/animais?fazenda_id={$this->fazenda}")
            ->assertOk()->assertJsonPath('pendencias.sugestoes', [])->assertJsonPath('pendencias.sugestoes_de_idade.0.tipo', 'boi');
    }
}
