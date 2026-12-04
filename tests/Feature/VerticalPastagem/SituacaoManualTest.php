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
            $this->situacao($piquete, $valor, '2026-12-05', "sit-3-{$i}")->assertStatus(422)
                ->assertJsonPath('mensagem', 'Escolha reforma, vedado ou queimado.');
        }

        $this->assertNull($this->linha($piquete)->situacao_manual);
        $this->assertSame([], $this->historico($piquete));
        $this->assertSame(0, $this->eventos());
    }

    public function test_data_no_futuro_ou_ausente_e_recusada(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Data');

        $this->situacao($piquete, 'vedado', '2026-12-11', 'sit-4a')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->situacao($piquete, 'vedado', null, 'sit-4b')->assertStatus(422)->assertJsonPath('mensagem', 'Informe a data.');
        $this->situacao($piquete, 'vedado', '2026-12-10', 'sit-4c')->assertOk();

        $this->assertSame('vedado', $this->linha($piquete)->situacao_manual);
        $this->assertCount(1, $this->historico($piquete));
    }

    public function test_a_resposta_traz_reenvio_detectado_e_o_piquete_com_a_situacao_lida(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Resposta', ['dias_descanso' => 14]);

        $r = $this->situacao($piquete, 'queimado', '2026-12-04', 'resp-1')->assertOk();

        $this->assertFalse($r->json('reenvio_detectado'));
        $this->assertSame($piquete, $r->json('piquete.id'));
        $this->assertSame('queimado', $r->json('piquete.situacao.codigo'));
        $this->assertSame('2026-12-04', $r->json('piquete.situacao.desde'));
        $this->assertSame(6, $r->json('piquete.situacao.dias'));
        $this->assertNull($r->json('piquete.situacao.prazo'));

        $reenvio = $this->situacao($piquete, 'queimado', '2026-12-04', 'resp-1')->assertOk();
        $this->assertTrue($reenvio->json('reenvio_detectado'));
        $this->assertSame('queimado', $reenvio->json('piquete.situacao.codigo'));
    }

    public function test_voltar_ao_calculo_ignora_a_data_e_a_resposta_traz_a_situacao_calculada(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Volta', ['dias_descanso' => 18]);
        $this->situacao($piquete, 'vedado', '2026-11-30', 'volta-1')->assertOk();

        $r = $this->situacao($piquete, null, '2026-12-09', 'volta-2')->assertOk();

        $this->assertSame('disponivel', $r->json('piquete.situacao.codigo'), 'nunca recebeu gado');
        $this->assertNull($this->linha($piquete)->situacao_manual_desde, 'a data mandada com null é ignorada');
    }

    public function test_a_mesma_situacao_com_outra_data_troca_a_data(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto da Data Nova');
        $this->situacao($piquete, 'reforma', '2026-11-15', 'dn-1')->assertOk();

        $this->situacao($piquete, 'reforma', '2026-12-02', 'dn-2')->assertOk();

        $this->assertSame('2026-12-02', substr((string) $this->linha($piquete)->situacao_manual_desde, 0, 10));
        $historico = $this->historico($piquete);
        $this->assertCount(2, $historico);
        $this->assertEquals(['2026-11-15', '2026-12-02'], array_map(fn ($v) => substr((string) $v, 0, 10), $historico[1]['alteracoes']['situacao_manual_desde']));
        $this->assertArrayNotHasKey('situacao_manual', $historico[1]['alteracoes'] ?? [], 'a situação não mudou: só a data');
    }

    public function test_o_historico_guarda_a_situacao_e_a_data_com_o_antes_e_o_depois(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Pasto do Antes e Depois');

        $this->situacao($piquete, 'vedado', '2026-11-22', 'ad-1')->assertOk();
        $this->situacao($piquete, 'queimado', '2026-12-05', 'ad-2')->assertOk();

        $historico = $this->historico($piquete);
        $this->assertSame([null, 'vedado'], $historico[0]['alteracoes']['situacao_manual']);
        $this->assertSame('2026-11-22', substr((string) $historico[0]['alteracoes']['situacao_manual_desde'][1], 0, 10));
        $this->assertSame(['vedado', 'queimado'], $historico[1]['alteracoes']['situacao_manual']);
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

        $this->situacao($alheio, 'reforma', '2026-12-01', 'sit-6')->assertStatus(422)->assertJsonPath('mensagem', 'Piquete não encontrado.');

        $this->assertNull($this->linha($alheio)->situacao_manual);
        $this->assertSame(0, DB::table('piquete_historico')->count());
    }
}
