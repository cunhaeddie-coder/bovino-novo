<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\MarcacaoCio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaReproducaoDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2b (DE21, QD2 = A): desfazer a marcação do cio lançada por engano (`POST /api/marcacoes-cio/{marcacao}/desfazer`).
 * A marcação não muda (INV-026). Só o exame positivo não desfeito da vaca, com `base_parto = 'cio'` e a data base no dia do cio,
 * segura: o cio lançado em dobro no mesmo dia sai sem prender. Valores diferentes em tudo (R3).
 */
class DesfazerMarcacaoCioTest extends TestCase
{
    use PreparaReproducaoDesfazivel;
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        Carbon::setTestNow('2026-12-08 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function rotaDoDesfazer(): string
    {
        return 'marcacoes-cio';
    }

    protected function tipoDoDesfazer(): string
    {
        return 'marcacao_cio';
    }

    protected function eventoDoDesfazer(): string
    {
        return 'marcacao_cio_desfeita';
    }

    protected function chaveDoRegistroNoEvento(): string
    {
        return 'marcacao_id';
    }

    protected function fraseDeJaDesfeito(): string
    {
        return 'Esta marcação de cio já foi desfeita em 08/12/2026.';
    }

    protected function tabelaDoRegistro(): string
    {
        return 'marcacoes_cio';
    }

    protected function novoRegistro(): int
    {
        $this->n++;

        return $this->cio($this->vaca(4000 + $this->n * 37)->id, $this->rufiao(8000 + $this->n * 91)->id, '2026-11-20', "cio-novo-{$this->n}")->id;
    }

    public function test_o_detalhe_guarda_a_vaca_o_rufiao_e_o_dia_e_o_cio_continua_na_tabela(): void
    {
        $vaca = $this->vaca(4310.0);
        $rufiao = $this->rufiao(8920.0);
        $cio = $this->cio($vaca->id, $rufiao->id, '2026-11-22', 'cio-detalhe');

        $this->desfazerORegistro($cio->id, 'desfaz-detalhe')->assertStatus(201);

        $this->assertSame(['vaca_id' => $vaca->id, 'rufiao_id' => $rufiao->id, 'dia' => '2026-11-22'], json_decode((string) DB::table('desfazeres')->sole()->detalhe, true));
        $this->assertSame(1, MarcacaoCio::count());
        $payload = json_decode((string) DB::table('eventos_dominio')->where('tipo', 'marcacao_cio_desfeita')->sole()->payload, true);
        $this->assertSame([$vaca->id, $rufiao->id], [$payload['vaca_id'], $payload['rufiao_id']]);
    }

    public function test_o_exame_positivo_contado_do_cio_segura_com_a_frase_e_o_fato(): void
    {
        $vaca = $this->vaca(4410.0);
        $cio = $this->cio($vaca->id, $this->rufiao(8810.0)->id, '2026-11-20', 'cio-preso');
        $exame = $this->exame($vaca->id, '2026-12-04', 'exame-preso');
        $this->assertSame('cio', $exame->base_parto);
        $antes = $this->retrato();

        $resposta = $this->desfazerORegistro($cio->id, 'desfaz-preso');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$vaca->id} teve a prenhez conferida em 04/12/2026. Desfaça o exame antes.");
        $resposta->assertJsonPath('fato.tipo', 'confirmacao_prenhez');
        $resposta->assertJsonPath('fato.id', $exame->id);
        $resposta->assertJsonPath('fato.animal_id', $vaca->id);
        $resposta->assertJsonPath('fato.data', '2026-12-04');
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_depois_de_desfazer_o_exame_o_cio_se_desfaz(): void
    {
        $vaca = $this->vaca(4520.0);
        $cio = $this->cio($vaca->id, $this->rufiao(8720.0)->id, '2026-11-21', 'cio-em-dois-passos');
        $exame = $this->exame($vaca->id, '2026-12-05', 'exame-em-dois-passos');
        $this->desfazerORegistro($cio->id, 'passo-0')->assertStatus(422);

        $this->desfazerPelaRota('confirmacoes-prenhez', $exame->id, 'passo-1')->assertStatus(201);
        $this->desfazerORegistro($cio->id, 'passo-2')->assertStatus(201);
    }

    public function test_o_exame_vazio_nao_segura_o_cio(): void
    {
        $vaca = $this->vaca(4630.0);
        $cio = $this->cio($vaca->id, $this->rufiao(8630.0)->id, '2026-11-19', 'cio-vazio');
        $this->exame($vaca->id, '2026-12-03', 'exame-vazio', 'negativo');

        $this->desfazerORegistro($cio->id, 'desfaz-vazio')->assertStatus(201);
    }

    public function test_o_exame_contado_de_outro_cio_nao_segura_este(): void
    {
        $vaca = $this->vaca(4740.0);
        $rufiao = $this->rufiao(8540.0);
        $antigo = $this->cio($vaca->id, $rufiao->id, '2026-10-02', 'cio-antigo');
        $recente = $this->cio($vaca->id, $rufiao->id, '2026-11-18', 'cio-recente');
        $exame = $this->exame($vaca->id, '2026-12-02', 'exame-do-recente');
        $this->assertSame('2026-11-18', $exame->data_base_parto->format('Y-m-d'));

        $this->desfazerORegistro($antigo->id, 'desfaz-antigo')->assertStatus(201);
        $this->desfazerORegistro($recente->id, 'desfaz-recente')->assertStatus(422);
    }

    public function test_o_cio_lancado_em_dobro_no_mesmo_dia_sai_sem_prender_e_o_ultimo_prende(): void
    {
        $vaca = $this->vaca(4850.0);
        $primeiro = $this->cio($vaca->id, $this->rufiao(8450.0)->id, '2026-11-17', 'cio-dobro-1');
        $segundo = $this->cio($vaca->id, $this->rufiao(8350.0)->id, '2026-11-17', 'cio-dobro-2');
        $this->exame($vaca->id, '2026-12-01', 'exame-do-dobro');

        $this->desfazerORegistro($segundo->id, 'dobro-a')->assertStatus(201);
        $resposta = $this->desfazerORegistro($primeiro->id, 'dobro-b');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$vaca->id} teve a prenhez conferida em 01/12/2026. Desfaça o exame antes.");
    }

    public function test_o_exame_contado_de_outra_vaca_nao_segura(): void
    {
        $umaVaca = $this->vaca(4960.0);
        $outraVaca = $this->vaca(5070.0);
        $rufiao = $this->rufiao(8250.0);
        $cio = $this->cio($umaVaca->id, $rufiao->id, '2026-11-20', 'cio-da-uma');
        $this->cio($outraVaca->id, $rufiao->id, '2026-11-20', 'cio-da-outra');
        $this->exame($outraVaca->id, '2026-12-04', 'exame-da-outra');

        $this->desfazerORegistro($cio->id, 'desfaz-da-uma')->assertStatus(201);
    }
}
