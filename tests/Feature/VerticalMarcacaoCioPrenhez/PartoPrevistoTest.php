<?php

namespace Tests\Feature\VerticalMarcacaoCioPrenhez;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\MarcacaoCioService;
use App\Services\ProtocoloReprodutivoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DAc6 (P10 (a), aprovada em 03/12/2026): o parto previsto conta da cobertura,
 * não do exame. A base é a data mais recente, até a data do exame, entre a
 * última marcação de cio da vaca e a última etapa retirada_ia cumprida de um
 * protocolo com ela; parto = base + os dias da raça (PA9; sem raça, 285); base_parto (cio ou inseminacao) e
 * data_base_parto gravados junto. Sem base: os três nulos. Só no positivo.
 */
class PartoPrevistoTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $jose;

    private int $rufiao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->rufiao = $this->animal(['funcao_reprodutiva' => 'rufiao'])->id;
    }

    private function animal(array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 2400, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'adulto',
        ]);
    }

    private function vaca(): int
    {
        return $this->animal(['sexo' => 'femea'])->id;
    }

    private function cio(int $vaca, string $data, string $chave): void
    {
        app(MarcacaoCioService::class)->registrar($this->jose, $this->fazenda, $vaca, $this->rufiao, "{$data} 06:00:00", $chave);
    }

    /** Inicia o protocolo (implante no dia 1) e cumpre a retirada_ia/IA em $dataIa (null: deixa só prevista). */
    private function inseminacao(array $vacas, string $inicio, ?string $dataIa, string $chave): void
    {
        $r = app(ProtocoloReprodutivoService::class)->iniciar($this->jose, $this->fazenda, $vacas, $inicio, $chave);
        if ($dataIa !== null) {
            app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $r['protocolo']->id, 'retirada_ia', $dataIa);
        }
    }

    private function exame(int $vaca, string $resultado, string $data, string $chave): ConfirmacaoPrenhez
    {
        return app(ConfirmacaoPrenhezService::class)->registrar($this->jose, $this->fazenda, $vaca, $resultado, 'toque', $data, $chave)['confirmacao']->fresh();
    }

    private function parto(ConfirmacaoPrenhez $c): ?string
    {
        return $c->data_parto_estimada?->toDateString();
    }

    private function desfeito(string $tipo, string $tabela): void
    {
        Desfazer::create([
            'fazenda_id' => $this->fazenda, 'tipo' => $tipo, 'registro_id' => (int) DB::table($tabela)->max('id'), 'ocorrencia' => 1,
            'usuario_id' => $this->jose, 'chave_idempotencia' => 'desfeito-'.$tipo.'-'.uniqid(),
        ]);
    }

    /** DE21: o cio desfeito deixa de ser base do parto previsto; o cio de antes, que não foi desfeito, volta a ser a base. */
    public function test_o_cio_desfeito_nao_e_base_do_parto_previsto(): void
    {
        $vaca = $this->vaca();
        $outra = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-d1');
        $this->cio($vaca, '2026-05-30', 'pp-cio-d2');
        $this->desfeito('marcacao_cio', 'marcacoes_cio');
        $this->cio($outra, '2026-05-12', 'pp-cio-d3');
        $this->desfeito('marcacao_cio', 'marcacoes_cio');

        $volta = $this->exame($vaca, 'positivo', '2026-07-01', 'pp-ex-d1');
        $semBase = $this->exame($outra, 'positivo', '2026-07-01', 'pp-ex-d2');

        $this->assertSame('2026-05-02', $volta->data_base_parto->toDateString());
        $this->assertSame('2027-02-11', $this->parto($volta));
        $this->assertNull($semBase->base_parto);
        $this->assertNull($this->parto($semBase));
    }

    /** DE21: a inseminação do protocolo desfeito deixa de ser base; o cio mais antigo volta. */
    public function test_a_inseminacao_do_protocolo_desfeito_nao_e_base_do_parto_previsto(): void
    {
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-d4');
        $this->inseminacao([$vaca], '2026-05-11', '2026-05-20', 'pp-prot-d1');
        $this->desfeito('protocolo_reprodutivo', 'protocolos_reprodutivos');

        $c = $this->exame($vaca, 'positivo', '2026-07-01', 'pp-ex-d3');

        $this->assertSame('cio', $c->base_parto);
        $this->assertSame('2026-05-02', $c->data_base_parto->toDateString());
    }

    public function test_com_cio_marcado_o_parto_conta_do_cio_e_nao_do_exame(): void
    {
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-1');

        $c = $this->exame($vaca, 'positivo', '2026-06-04', 'pp-ex-1');

        $this->assertSame('2027-02-11', $this->parto($c)); // 2026-05-02 + 285 (a conta do exame daria 2027-03-14)
        $this->assertSame('cio', $c->base_parto);
        $this->assertSame('2026-05-02', $c->data_base_parto->toDateString());
    }

    public function test_inseminacao_mais_recente_que_o_cio_vira_a_base(): void
    {
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-2');
        $this->inseminacao([$vaca, $this->vaca()], '2026-05-11', '2026-05-20', 'pp-prot-2');

        $c = $this->exame($vaca, 'positivo', '2026-07-01', 'pp-ex-2');

        $this->assertSame('2027-03-01', $this->parto($c));
        $this->assertSame('inseminacao', $c->base_parto);
        $this->assertSame('2026-05-20', $c->data_base_parto->toDateString());
    }

    public function test_cio_mais_recente_que_a_inseminacao_fica_com_o_cio(): void
    {
        $vaca = $this->vaca();
        $this->inseminacao([$vaca], '2026-04-01', '2026-04-10', 'pp-prot-3');
        $this->cio($vaca, '2026-05-25', 'pp-cio-3');

        $c = $this->exame($vaca, 'positivo', '2026-07-01', 'pp-ex-3');

        $this->assertSame('2027-03-06', $this->parto($c));
        $this->assertSame('cio', $c->base_parto);
        $this->assertSame('2026-05-25', $c->data_base_parto->toDateString());
    }

    public function test_cio_depois_da_data_do_exame_nao_conta(): void
    {
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-4a');
        $this->cio($vaca, '2026-07-01', 'pp-cio-4b');

        $c = $this->exame($vaca, 'positivo', '2026-06-04', 'pp-ex-4');

        $this->assertSame('2027-02-11', $this->parto($c));
        $this->assertSame('2026-05-02', $c->data_base_parto->toDateString());
    }

    public function test_cio_no_mesmo_dia_do_exame_conta(): void
    {
        // "até a data do exame" é inclusivo: o cio do dia do exame vira a base.
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-06-04', 'pp-cio-4c');

        $c = $this->exame($vaca, 'positivo', '2026-06-04', 'pp-ex-4c');

        $this->assertSame('cio', $c->base_parto);
        $this->assertSame('2026-06-04', $c->data_base_parto->toDateString());
        $this->assertSame('2027-03-16', $this->parto($c));
    }

    public function test_so_conta_o_cio_da_propria_vaca_e_a_inseminacao_cumprida(): void
    {
        $vaca = $this->vaca();
        $outra = $this->vaca();
        $this->cio($outra, '2026-05-02', 'pp-cio-5');
        $this->inseminacao([$vaca], '2026-05-10', null, 'pp-prot-5'); // retirada_ia só prevista

        $c = $this->exame($vaca, 'positivo', '2026-06-04', 'pp-ex-5');

        $this->assertNull($c->base_parto);
        $this->assertNull($c->data_base_parto);
        $this->assertNull($c->data_parto_estimada);
    }

    public function test_sem_nenhuma_cobertura_parto_base_e_data_da_base_ficam_nulos(): void
    {
        $vaca = $this->vaca();

        $c = $this->exame($vaca, 'positivo', '2026-06-04', 'pp-ex-6');

        $this->assertNull($c->data_parto_estimada);
        $this->assertNull($c->base_parto);
        $this->assertNull($c->data_base_parto);
    }

    public function test_resultado_negativo_nao_tem_parto_nem_base(): void
    {
        $vaca = $this->vaca();
        $this->cio($vaca, '2026-05-02', 'pp-cio-7');

        $c = $this->exame($vaca, 'negativo', '2026-06-04', 'pp-ex-7');

        $this->assertNull($c->data_parto_estimada);
        $this->assertNull($c->base_parto);
        $this->assertNull($c->data_base_parto);
    }

    public function test_o_evento_leva_a_base_do_parto(): void
    {
        $comCio = $this->vaca();
        $semCobertura = $this->vaca();
        $this->cio($comCio, '2026-05-02', 'pp-cio-8');

        $this->exame($comCio, 'positivo', '2026-06-04', 'pp-ex-8a');
        $this->exame($semCobertura, 'positivo', '2026-06-04', 'pp-ex-8b');

        $a = EventoDominio::where('chave_idempotencia', 'pp-ex-8a:evento')->sole()->payload;
        $this->assertSame('2027-02-11', $a['data_parto_estimada']);
        $this->assertSame('cio', $a['base_parto']);
        $this->assertSame('2026-05-02', $a['data_base_parto']);

        $b = EventoDominio::where('chave_idempotencia', 'pp-ex-8b:evento')->sole()->payload;
        $this->assertNull($b['data_parto_estimada']);
        $this->assertNull($b['base_parto']);
        $this->assertNull($b['data_base_parto']);
    }
}
