<?php

namespace Tests\Feature\VerticalMorte;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Lote;
use App\Models\Morte;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\MorteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 7 (Morte) — nasce de VERTICAL-MORTE.md e
 * SCHEMA-CONTRATO-MORTE.md. Reproduz LAB-SA-007 (sem lote) e LAB-FA-002
 * (com lote, INV-001).
 */
class MorteDominioTest extends TestCase
{
    use RefreshDatabase;

    private MorteService $mortes;

    private int $fazenda;

    private int $jose;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mortes = app(MorteService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    /** LAB-SA-007 — bezerro morre, sem valor de aquisição capitalizado. 🟢 acerto no Atual, reproduzido aqui. */
    public function test_morte_sem_lote_da_baixa_limpa_sem_recalculo(): void
    {
        $bezerro = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo']);

        $resultado = $this->mortes->registrar($this->jose, $this->fazenda, [$bezerro->id], 'acidente', '2026-01-01 08:00:00', 'morte-1');

        $this->assertFalse($resultado['reenvio_detectado']);
        $this->assertSame('morto', $bezerro->fresh()->status);
        $this->assertSame('2026-01-01', $bezerro->fresh()->data_saida->toDateString());
    }

    /** LAB-FA-002 — 10 vacas morrem com valor capitalizado. 🔴 erro no Atual (INV-001 violado) — corrigido aqui. */
    public function test_morte_com_lote_nao_toca_o_custo_dos_que_ficam_inv001(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote de teste']);
        $custos = [1850.00, 3420.00, 2710.00, 1990.00, 2230.00, 3105.00, 1760.00, 2480.00, 2950.00, 3300.00, 2600.00, 2100.00];
        $todas = collect($custos)
            ->map(fn ($custo) => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id)
            ->all();
        $vacas = array_slice($todas, 0, 10);
        $ficam = array_slice($todas, 10);

        $this->mortes->registrar($this->jose, $this->fazenda, $vacas, 'doença', '2026-01-01 08:00:00', 'morte-fa-002');

        $ativos = Animal::where('lote_id', $lote->id)->where('status', 'ativo');
        $this->assertSame(2, $ativos->count(), 'baixa_de_10_vacas_do_lote');
        $this->assertEqualsWithDelta(4700.00, (float) $ativos->sum('custo_aquisicao'), 0.001, 'quem_ficou_mantem_o_proprio_custo_inv001');
        $this->assertEqualsWithDelta(2600.00, (float) Animal::find($ficam[0])->custo_aquisicao, 0.001);

        foreach ($vacas as $vacaId) {
            $this->assertSame('morto', Animal::find($vacaId)->status);
        }
    }

    public function test_morte_coletiva_e_1_evento_referenciando_n_animais(): void
    {
        $animais = collect(range(1, 5))
            ->map(fn () => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo'])->id)
            ->all();

        $resultado = $this->mortes->registrar($this->jose, $this->fazenda, $animais, 'raio', '2026-01-01 08:00:00', 'morte-coletiva');

        $this->assertSame(1, Morte::where('fazenda_id', $this->fazenda)->count(), 'um_unico_evento');
        $this->assertSame($animais, $resultado['morte']->animal_ids);
    }

    public function test_morte_nunca_gera_obrigacao_financeira(): void
    {
        $animal = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo']);
        $this->mortes->registrar($this->jose, $this->fazenda, [$animal->id], 'desconhecida', '2026-01-01 08:00:00', 'morte-sem-financeiro');

        $this->assertSame(0, ObrigacaoFinanceira::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame(0, Venda::where('fazenda_id', $this->fazenda)->count());
    }

    public function test_evento_dominio_e_disparado(): void
    {
        $animal = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo']);
        $this->mortes->registrar($this->jose, $this->fazenda, [$animal->id], 'doença', '2026-01-01 08:00:00', 'morte-evento');

        $evento = EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'morte_registrada')->first();
        $this->assertNotNull($evento);
    }

    public function test_reenvio_da_mesma_chave_e_idempotente(): void
    {
        $animal = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo']);
        $primeiro = $this->mortes->registrar($this->jose, $this->fazenda, [$animal->id], 'doença', '2026-01-01 08:00:00', 'morte-x');
        $segundo = $this->mortes->registrar($this->jose, $this->fazenda, [$animal->id], 'doença', '2026-01-01 08:00:00', 'morte-x');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['morte']->id, $segundo['morte']->id);
    }
}
