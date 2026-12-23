<?php

namespace Tests\Feature\VerticalDesmama;

use App\Exceptions\PedeConfirmacao;
use App\Models\Animal;
use App\Models\InformacaoDeIdade;
use App\Services\ConfiguracaoFazendaService;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\DesmamaService;
use App\Services\FichaDoAnimal;
use App\Services\Rebanho\PendenciasDoRebanho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * E5-A2.10 (DI1 a DI4, VD3): a pergunta da desmama cedo, o motivo, a idade no histórico e o valor pela raça do bezerro.
 * Valores diferentes por raça e por sexo (R3): "Outras raças" R$ 2.130,00 e R$ 1.870,00; meio-sangue Angus R$ 2.450,00 e
 * R$ 2.050,00; comprado R$ 1.400,00.
 */
class DesmamaPelaIdadeERacaTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private int $chave = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    /** O bezerro nascido na fazenda com `$meses` de idade no dia `$dia` (hoje, se nada for dito). */
    private function bezerro(?int $meses, array $extra = [], ?string $dia = null): Animal
    {
        $nascimento = $meses === null ? null
            : Carbon::createFromFormat('!Y-m-d', $dia ?? $this->hoje(), 'UTC')->subMonthsNoOverflow($meses)->subDays(2)->format('Y-m-d');

        return $this->animal($extra + [
            'sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda',
            'raca' => 'Nelore', 'data_entrada' => $nascimento,
        ]);
    }

    private function valores(array $campos): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->bruno, $this->fazenda, $campos, 'cfg-'.++$this->chave);
    }

    private function valoresComAngus(): void
    {
        $this->valores([
            'valor_desmama_macho' => 2130, 'valor_desmama_femea' => 1870,
            'racas' => [['raca' => 'Meio-sangue Angus', 'valor_macho' => 2450, 'valor_femea' => 2050]],
        ]);
    }

    /** @param  array<string, mixed>  $corpo */
    private function enviar(array $corpo)
    {
        return $this->withToken($this->token)->postJson('/api/desmamas', $corpo + ['fazenda_id' => $this->fazenda, 'data' => $this->hoje()]);
    }

    private function desmamar(array $ids, ?string $motivo = null, bool $confirma = false, ?string $dia = null): array
    {
        return app(DesmamaService::class)->registrar(
            $this->bruno, $this->fazenda, $ids, $dia ?? $this->hoje(), 'des-'.++$this->chave, $motivo, $confirma,
        );
    }

    private function pergunta(callable $acao): PedeConfirmacao
    {
        try {
            $acao();
        } catch (PedeConfirmacao $e) {
            return $e;
        }
        $this->fail('a desmama devia ter perguntado');
    }

    /** O item de desmama da ficha do animal. */
    private function naFicha(int $id): array
    {
        $historico = app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $id)['historico'];

        return collect($historico)->firstWhere('tipo', 'desmama');
    }

    private function custo(int $id): float
    {
        return (float) DB::table('animais')->where('id', $id)->value('custo_aquisicao');
    }

    // ---- a pergunta -----------------------------------------------------------------------

    public function test_quarenta_bezerros_com_tres_abaixo_da_faixa_perguntam_e_com_a_confirmacao_gravam_o_motivo_em_cada_um(): void
    {
        // O dia da desmama é 90 dias atrás: hoje todos teriam mais de 6 meses, e a idade que vale é a daquele dia.
        $dia = $this->dia(-90);
        $ids = [];
        foreach (range(1, 37) as $i) {
            $ids[] = $this->bezerro(7, dia: $dia)->id;
        }
        $novos = [$this->bezerro(5, dia: $dia)->id, $this->bezerro(4, dia: $dia)->id, $this->bezerro(3, dia: $dia)->id];
        $ids = [...$ids, ...$novos];
        $antes = $this->retrato();

        $r = $this->enviar(['animal_ids' => $ids, 'data' => $dia, 'chave_idempotencia' => 'lote'])->assertStatus(422);

        $r->assertExactJson([
            'mensagem' => '3 bezerros têm menos de 6 meses. Desmamar mesmo assim?',
            'codigo' => 'desmama_pede_confirmacao',
            'pergunta' => [
                'animais' => [
                    ['animal_id' => $novos[0], 'meses' => 5, 'estimada' => false],
                    ['animal_id' => $novos[1], 'meses' => 4, 'estimada' => false],
                    ['animal_id' => $novos[2], 'meses' => 3, 'estimada' => false],
                ],
                'desmama_de_meses' => 6,
                'desmama_ate_meses' => 10,
            ],
        ]);
        $this->assertSame($antes, $this->retrato(), 'a pergunta não grava nada');

        $corpo = ['animal_ids' => $ids, 'data' => $dia, 'chave_idempotencia' => 'lote', 'motivo' => 'seca, vacas magras', 'confirma_desmama_cedo' => true];
        $this->enviar($corpo)->assertStatus(201)->assertJsonPath('desmama.motivo', 'seca, vacas magras');

        foreach ([$ids[0] => 7, $ids[36] => 7, $novos[1] => 4] as $id => $meses) {
            $item = $this->naFicha($id);
            $this->assertSame('seca, vacas magras', $item['motivo']);
            $this->assertSame($meses, $item['meses']);
            $this->assertFalse($item['estimada']);
        }

        // o reenvio de uma desmama já gravada não pergunta de novo, mesmo sem a confirmação
        unset($corpo['confirma_desmama_cedo']);
        $this->enviar($corpo)->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, DB::table('desmamas')->count());
    }

    public function test_o_comeco_da_faixa_e_o_das_configuracoes_e_quem_tem_a_idade_dele_passa(): void
    {
        $seis = $this->bezerro(6);
        $this->desmamar([$seis->id]);
        $this->assertSame('jovem', $seis->fresh()->categoria);

        $um = $this->bezerro(4);
        $this->assertSame('1 bezerro tem menos de 6 meses. Desmamar mesmo assim?', $this->pergunta(fn () => $this->desmamar([$um->id]))->getMessage());

        app(ConfiguracaoFazendaService::class)->gravarIdades($this->bruno, $this->fazenda, ['desmama_de_meses' => 4, 'desmama_ate_meses' => 9], 'idades');
        $this->desmamar([$um->id]);
        $this->assertSame('jovem', $um->fresh()->categoria);

        $tres = $this->bezerro(3);
        $pergunta = $this->pergunta(fn () => $this->desmamar([$tres->id]))->pergunta;
        $this->assertSame([4, 9], [$pergunta['desmama_de_meses'], $pergunta['desmama_ate_meses']]);
    }

    public function test_o_bezerro_sem_idade_nao_entra_no_aviso_e_o_comprado_com_a_idade_entra_como_estimada(): void
    {
        $semIdade = $this->bezerro(null, ['tipo_origem' => 'comprado', 'custo_aquisicao' => 1400]);
        $semDia = $this->bezerro(null);
        $comprado = $this->bezerro(null, ['tipo_origem' => 'comprado', 'custo_aquisicao' => 1400]);
        $informacao = InformacaoDeIdade::create([
            'fazenda_id' => $this->fazenda, 'usuario_id' => $this->bruno, 'origem' => 'informar', 'dia' => $this->hoje(), 'chave_idempotencia' => 'idade',
        ]);
        $informacao->animais()->create(['animal_id' => $comprado->id, 'nascimento_estimado' => $this->dia(-95)]);

        $pergunta = $this->pergunta(fn () => $this->desmamar([$semIdade->id, $semDia->id, $comprado->id]))->pergunta;
        $this->assertSame([['animal_id' => $comprado->id, 'meses' => 3, 'estimada' => true]], $pergunta['animais']);

        $this->desmamar([$semIdade->id, $semDia->id]);
        $item = $this->naFicha($semIdade->id);
        $this->assertNull($item['meses']);
        $this->assertNull($item['estimada']);
        $this->assertNull($item['valor'], 'o comprado não ganha valor');

        $this->desmamar([$comprado->id], confirma: true);
        $this->assertSame([3, true], [$this->naFicha($comprado->id)['meses'], $this->naFicha($comprado->id)['estimada']]);
    }

    // ---- o motivo ----------------------------------------------------------------------------

    public function test_o_motivo_vai_ate_200_letras_e_em_branco_nao_grava(): void
    {
        $um = $this->bezerro(8);
        $this->recusado(fn () => $this->desmamar([$um->id], str_repeat('ã', 201)), 'O motivo pode ter no máximo 200 letras.');
        $this->assertSame(0, DB::table('desmamas')->count());

        $this->desmamar([$um->id], str_repeat('ã', 200));
        $this->assertSame(str_repeat('ã', 200), $this->naFicha($um->id)['motivo']);

        $outro = $this->bezerro(8);
        $this->desmamar([$outro->id], '   ');
        $this->assertNull($this->naFicha($outro->id)['motivo']);
    }

    public function test_o_desfazer_mantem_o_motivo_na_linha_desfeita(): void
    {
        $this->valoresComAngus();
        $um = $this->bezerro(4);
        $desmama = $this->desmamar([$um->id], 'seca, vacas magras', true)['desmama'];
        $this->assertSame(2130.0, $this->naFicha($um->id)['valor']);

        app(DesfazerDesmamaService::class)->desfazer($this->bruno, $this->fazenda, $desmama->id, 'desfaz');

        $item = $this->naFicha($um->id);
        $this->assertNotNull($item['desfeita']);
        $this->assertSame('seca, vacas magras', $item['motivo']);
        $this->assertSame(4, $item['meses']);
    }

    // ---- o valor pela raça -------------------------------------------------------------------

    public function test_o_valor_e_o_da_raca_e_do_sexo_e_sem_linha_o_de_outras_racas(): void
    {
        $this->valoresComAngus();
        $angusMacho = $this->bezerro(8, ['raca' => 'MEIO-SANGUE  angus']);
        $angusFemea = $this->bezerro(8, ['raca' => 'Meio-sangue Angus', 'sexo' => 'femea']);
        $nelore = $this->bezerro(8);
        $semRaca = $this->bezerro(8, ['raca' => null, 'sexo' => 'femea']);
        $comprado = $this->bezerro(8, ['raca' => 'Meio-sangue Angus', 'tipo_origem' => 'comprado', 'custo_aquisicao' => 1400]);

        $this->desmamar([$angusMacho->id, $angusFemea->id, $nelore->id, $semRaca->id, $comprado->id]);

        $this->assertSame(2450.0, $this->custo($angusMacho->id));
        $this->assertSame(2050.0, $this->custo($angusFemea->id));
        $this->assertSame(2130.0, $this->custo($nelore->id));
        $this->assertSame(1870.0, $this->custo($semRaca->id));
        $this->assertSame(1400.0, $this->custo($comprado->id), 'o custo da compra fica');
        $this->assertSame(2450.0, $this->naFicha($angusMacho->id)['valor']);
        $this->assertNull($this->naFicha($comprado->id)['valor']);
    }

    public function test_a_raca_acha_a_linha_sem_acento_e_o_sexo_em_branco_na_linha_fica_pendente(): void
    {
        $this->valores([
            'valor_desmama_macho' => 2130, 'valor_desmama_femea' => 1870,
            'racas' => [['raca' => 'Guzerá', 'valor_macho' => 2310]],
        ]);
        $macho = $this->bezerro(8, ['raca' => 'GUZERA']);
        $femea = $this->bezerro(8, ['raca' => 'Guzerá', 'sexo' => 'femea']);

        $this->desmamar([$macho->id, $femea->id]);

        $this->assertSame(2310.0, $this->custo($macho->id));
        $this->assertSame(0.0, $this->custo($femea->id), 'a linha com o sexo em branco não cai em "Outras raças"');
        $this->assertSame([$femea->id], app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['valor_de_desmama']);
    }

    public function test_usar_o_valor_das_configuracoes_na_pendencia_usa_o_da_raca(): void
    {
        $pendente = $this->animal([
            'sexo' => 'macho', 'categoria' => 'jovem', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'raca' => 'meio-sangue angus',
        ]);
        $this->valores(['racas' => [['raca' => 'Meio-sangue Angus', 'valor_macho' => 2450]]]);
        $linhas = DB::table('animais')->where('id', $pendente->id)->get();
        $this->assertStringStartsWith('com ', $this->recusado(fn () => PendenciasDoRebanho::recusarCustoPendente($this->fazenda, $linhas, 'sem %s', 'com %s')));

        app(DesmamaService::class)->usarValorDasConfiguracoes($this->bruno, $this->fazenda, [$pendente->id], 'usar');

        $this->assertSame(2450.0, $this->custo($pendente->id));
    }

    public function test_as_idades_e_os_valores_por_raca_sao_lidos_uma_vez_para_a_lista_inteira(): void
    {
        $this->valoresComAngus();
        $ids = array_map(fn () => $this->bezerro(8, ['tipo_origem' => 'comprado'])->id, range(1, 12));

        DB::enableQueryLog();
        $this->desmamar($ids);
        $consultas = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        foreach (['valores_desmama_raca', 'informacao_idade_animais'] as $tabela) {
            $this->assertCount(1, $consultas->filter(fn (string $q) => str_contains($q, $tabela)), $tabela);
        }
    }
}
