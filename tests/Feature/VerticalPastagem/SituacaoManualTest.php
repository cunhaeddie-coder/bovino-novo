<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\EventoDominio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * A situação à mão do piquete (DAp5, INV-069): reforma, vedado ou queimado,
 * com data; null volta ao cálculo. Nenhum valor calculado é aceito.
 * Hoje fixo em 10/12/2026.
 */
class SituacaoManualTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Fazenda Santa Rita', 'rita@santarita.com');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function situacao(int $piquete, ?string $situacao, ?string $data, string $chave): TestResponse
    {
        return $this->como($this->token)->postJson("/api/piquetes/{$piquete}/situacao", [
            'fazenda_id' => $this->fazenda, 'situacao' => $situacao, 'data' => $data, 'chave_idempotencia' => $chave,
        ]);
    }

    private function linha(int $piquete): object
    {
        return DB::table('piquetes')->where('id', $piquete)->first();
    }

    private function eventos(): int
    {
        return EventoDominio::where('tipo', 'piquete_situacao_alterada')->where('fazenda_id', $this->fazenda)->count();
    }

    private function historico(int $piquete): array
    {
        return DB::table('piquete_historico')->where('piquete_id', $piquete)->where('tipo', 'situacao')->orderBy('id')->get()
            ->map(fn ($h) => ['alteracoes' => json_decode($h->alteracoes, true), 'usuario_id' => (int) $h->usuario_id])->all();
    }

    public function test_marcar_reforma_grava_a_situacao_a_data_o_historico_e_o_evento(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Reforma');

        $resposta = $this->situacao($piquete, 'reforma', '2026-12-03', 'sit-1');

        $resposta->assertOk();
        $linha = $this->linha($piquete);
        $this->assertSame('reforma', $linha->situacao_manual);
        $this->assertSame('2026-12-03', substr((string) $linha->situacao_manual_desde, 0, 10));
        $historico = $this->historico($piquete);
        $this->assertCount(1, $historico);
        $this->assertSame($this->dono, $historico[0]['usuario_id']);
        $this->assertStringContainsString('reforma', json_encode($historico[0]['alteracoes']));
        $this->assertSame(1, $this->eventos());
    }

    public function test_trocar_a_situacao_e_voltar_ao_calculo_com_null_limpa_a_situacao_e_a_data(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto Vedado');

        $this->situacao($piquete, 'vedado', '2026-11-20', 'sit-2a')->assertOk();
        $this->situacao($piquete, 'queimado', '2026-12-01', 'sit-2b')->assertOk();
        $this->assertSame('queimado', $this->linha($piquete)->situacao_manual);
        $this->assertSame('2026-12-01', substr((string) $this->linha($piquete)->situacao_manual_desde, 0, 10));

        $this->situacao($piquete, null, null, 'sit-2c')->assertOk();

        $linha = $this->linha($piquete);
        $this->assertNull($linha->situacao_manual);
        $this->assertNull($linha->situacao_manual_desde);
        $this->assertCount(3, $this->historico($piquete));
        $this->assertSame(3, $this->eventos());
    }

    public function test_valor_calculado_ou_desconhecido_e_recusado_sem_efeito(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto Calculado');

        foreach (['em_uso', 'em_descanso', 'disponivel', 'Em uso', 'alagado'] as $i => $valor) {
            $this->situacao($piquete, $valor, '2026-12-05', "sit-3-{$i}")->assertStatus(422);
        }

        $this->assertNull($this->linha($piquete)->situacao_manual);
        $this->assertSame([], $this->historico($piquete));
        $this->assertSame(0, $this->eventos());
    }

    public function test_data_no_futuro_ou_ausente_e_recusada(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Data');

        $this->situacao($piquete, 'vedado', '2026-12-11', 'sit-4a')->assertStatus(422);
        $this->situacao($piquete, 'vedado', null, 'sit-4b')->assertStatus(422);
        $this->situacao($piquete, 'vedado', '2026-12-10', 'sit-4c')->assertOk();

        $this->assertSame('vedado', $this->linha($piquete)->situacao_manual);
        $this->assertCount(1, $this->historico($piquete));
    }

    public function test_reenvio_com_a_mesma_chave_nao_grava_de_novo(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto Repetido');

        $this->situacao($piquete, 'reforma', '2026-12-02', 'sit-5')->assertOk();
        $this->situacao($piquete, 'reforma', '2026-12-02', 'sit-5')->assertOk();

        $this->assertCount(1, $this->historico($piquete));
        $this->assertSame(1, $this->eventos());
    }

    public function test_sem_a_chave_e_recusado(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto Sem Chave');

        $this->como($this->token)->postJson("/api/piquetes/{$piquete}/situacao", [
            'fazenda_id' => $this->fazenda, 'situacao' => 'reforma', 'data' => '2026-12-01',
        ])->assertStatus(422);

        $this->assertNull($this->linha($piquete)->situacao_manual);
    }

    public function test_piquete_de_outra_fazenda_nao_muda_a_situacao(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Sítio do Lago', 'lago@sitio.com');
        $alheio = $this->piquete($outraFazenda, 'Pasto Alheio');

        $this->situacao($alheio, 'reforma', '2026-12-01', 'sit-6')->assertStatus(422);

        $this->assertNull($this->linha($alheio)->situacao_manual);
        $this->assertSame(0, DB::table('piquete_historico')->count());
    }
}
