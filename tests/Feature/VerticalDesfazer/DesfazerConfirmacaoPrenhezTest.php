<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\ConfirmacaoPrenhez;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaReproducaoDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2b (DE21, QD1 = A): desfazer o exame de prenhez lançado por engano (`POST /api/confirmacoes-prenhez/{confirmacao}/desfazer`).
 * O exame não muda (INV-026). Nada o segura (como a saúde): o nascimento não depende dele. Valores diferentes em tudo (R3).
 */
class DesfazerConfirmacaoPrenhezTest extends TestCase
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
        return 'confirmacoes-prenhez';
    }

    protected function tipoDoDesfazer(): string
    {
        return 'confirmacao_prenhez';
    }

    protected function eventoDoDesfazer(): string
    {
        return 'confirmacao_prenhez_desfeita';
    }

    protected function chaveDoRegistroNoEvento(): string
    {
        return 'confirmacao_id';
    }

    protected function fraseDeJaDesfeito(): string
    {
        return 'Este exame já foi desfeito em 08/12/2026.';
    }

    protected function tabelaDoRegistro(): string
    {
        return 'confirmacoes_prenhez';
    }

    protected function novoRegistro(): int
    {
        $this->n++;

        return $this->exame($this->vaca(4000 + $this->n * 41)->id, '2026-12-03', "exame-novo-{$this->n}")->id;
    }

    public function test_o_detalhe_do_exame_positivo_com_cobertura(): void
    {
        $vaca = $this->vaca(4215.0);
        $this->cio($vaca->id, $this->rufiao(8815.0)->id, '2026-11-20', 'cio-do-exame');
        $exame = $this->exame($vaca->id, '2026-12-04', 'exame-positivo');

        $this->desfazerORegistro($exame->id, 'desfaz-positivo')->assertStatus(201);

        $this->assertSame(
            ['vaca_id' => $vaca->id, 'resultado' => 'positivo', 'data_parto_estimada' => '2027-08-30'],
            json_decode((string) DB::table('desfazeres')->sole()->detalhe, true)
        );
        $this->assertSame(1, ConfirmacaoPrenhez::count());
    }

    public function test_o_detalhe_do_exame_vazio_e_do_positivo_sem_cobertura_tem_a_data_nula(): void
    {
        $vaca = $this->vaca(4325.0);
        $outra = $this->vaca(4435.0);
        $vazio = $this->exame($vaca->id, '2026-12-02', 'exame-vazio', 'negativo');
        $semCobertura = $this->exame($outra->id, '2026-12-03', 'exame-sem-cobertura');

        $this->desfazerORegistro($vazio->id, 'desfaz-vazio')->assertStatus(201);
        $this->desfazerORegistro($semCobertura->id, 'desfaz-sem-cobertura')->assertStatus(201);

        $detalhes = DB::table('desfazeres')->orderBy('id')->pluck('detalhe')->map(fn ($d) => json_decode((string) $d, true))->all();
        $this->assertSame(['vaca_id' => $vaca->id, 'resultado' => 'negativo', 'data_parto_estimada' => null], $detalhes[0]);
        $this->assertSame(['vaca_id' => $outra->id, 'resultado' => 'positivo', 'data_parto_estimada' => null], $detalhes[1]);
    }

    public function test_nada_segura_o_exame_nem_o_nascimento_que_veio_depois(): void
    {
        $vaca = $this->vaca(4545.0);
        $exame = $this->exame($vaca->id, '2026-11-02', 'exame-com-parto');
        $this->desfazerPelaRota('marcacoes-cio', $this->cio($vaca->id, $this->rufiao(8445.0)->id, '2026-11-25', 'cio-depois')->id, 'cio-do-lado')->assertStatus(201);
        $this->leite($vaca->id, '2026-12-01', 17.5, 6.25, 'leite-depois');

        $this->desfazerORegistro($exame->id, 'desfaz-exame-solto')->assertStatus(201);
    }
}
