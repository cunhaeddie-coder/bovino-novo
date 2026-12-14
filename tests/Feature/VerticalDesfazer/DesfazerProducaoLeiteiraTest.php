<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\ProducaoLeiteira;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaReproducaoDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2b (DE21): desfazer o lançamento do leite (`POST /api/producoes-leiteiras/{producao}/desfazer`), o da vaca e o
 * total de todas juntas. O lançamento não muda (INV-026). Nada o segura. Quantidades diferentes em tudo (R3).
 */
class DesfazerProducaoLeiteiraTest extends TestCase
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
        return 'producoes-leiteiras';
    }

    protected function tipoDoDesfazer(): string
    {
        return 'producao_leiteira';
    }

    protected function eventoDoDesfazer(): string
    {
        return 'producao_leiteira_desfeita';
    }

    protected function chaveDoRegistroNoEvento(): string
    {
        return 'producao_id';
    }

    protected function fraseDeJaDesfeito(): string
    {
        return 'Este lançamento de leite já foi desfeito em 08/12/2026.';
    }

    protected function tabelaDoRegistro(): string
    {
        return 'producoes_leiteiras';
    }

    protected function novoRegistro(): int
    {
        $this->n++;

        return $this->leite($this->vaca(4000 + $this->n * 43)->id, '2026-12-03', 20.5 + $this->n, 7.25 + $this->n, "leite-novo-{$this->n}")->id;
    }

    public function test_o_leite_da_vaca_guarda_o_detalhe_e_o_lancamento_continua(): void
    {
        $vaca = $this->vaca(4777.0);
        $leite = $this->leite($vaca->id, '2026-12-05', 18.4, 6.7, 'leite-da-vaca');

        $this->desfazerORegistro($leite->id, 'desfaz-da-vaca')->assertStatus(201);

        $this->assertSame(
            ['animal_id' => $vaca->id, 'dia' => '2026-12-05', 'quantidade_total' => 18.4, 'quantidade_vendida' => 6.7],
            json_decode((string) DB::table('desfazeres')->sole()->detalhe, true)
        );
        $this->assertSame(1, ProducaoLeiteira::count());
    }

    public function test_o_total_de_todas_juntas_desfaz_sem_animal(): void
    {
        $vaca = $this->vaca(4888.0);
        $this->leite($vaca->id, '2026-12-05', 13.3, 2.2, 'leite-de-uma');
        $total = $this->leite(null, '2026-12-06', 112.75, 40.5, 'leite-de-todas');

        $this->desfazerORegistro($total->id, 'desfaz-de-todas')->assertStatus(201);

        $this->assertSame(
            ['animal_id' => null, 'dia' => '2026-12-06', 'quantidade_total' => 112.75, 'quantidade_vendida' => 40.5],
            json_decode((string) DB::table('desfazeres')->sole()->detalhe, true)
        );
        $payload = json_decode((string) DB::table('eventos_dominio')->where('tipo', 'producao_leiteira_desfeita')->sole()->payload, true);
        $this->assertNull($payload['animal_id']);
    }

    public function test_desfazer_um_lancamento_nao_mexe_no_outro(): void
    {
        $vaca = $this->vaca(4999.0);
        $um = $this->leite($vaca->id, '2026-12-04', 15.1, 3.3, 'leite-um');
        $outro = $this->leite($vaca->id, '2026-12-05', 16.2, 4.4, 'leite-outro');

        $this->desfazerORegistro($um->id, 'desfaz-um')->assertStatus(201);

        $this->assertSame([$um->id], DB::table('desfazeres')->pluck('registro_id')->map(fn ($i) => (int) $i)->all());
        $this->desfazerORegistro($outro->id, 'desfaz-outro')->assertStatus(201);
    }
}
