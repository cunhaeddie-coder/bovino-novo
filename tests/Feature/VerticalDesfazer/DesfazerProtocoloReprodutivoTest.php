<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\ProtocoloReprodutivo;
use App\Services\MorteService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaReproducaoDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2b (DE21, QD2 = A): desfazer o protocolo reprodutivo (`POST /api/protocolos-reprodutivos/{protocolo}/desfazer`),
 * com etapas feitas, interrompido ou de vários animais. O protocolo não muda (INV-026). Só o exame positivo não desfeito de uma
 * vaca dele, com `base_parto = 'inseminacao'` no dia da retirada feita, segura; as etapas feitas não seguram. Depois do desfazer,
 * o `cumprirEtapa` recusa e a saída não fecha nem reabre etapa dele. Valores diferentes em tudo (R3).
 */
class DesfazerProtocoloReprodutivoTest extends TestCase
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
        return 'protocolos-reprodutivos';
    }

    protected function tipoDoDesfazer(): string
    {
        return 'protocolo_reprodutivo';
    }

    protected function eventoDoDesfazer(): string
    {
        return 'protocolo_reprodutivo_desfeito';
    }

    protected function chaveDoRegistroNoEvento(): string
    {
        return 'protocolo_id';
    }

    protected function fraseDeJaDesfeito(): string
    {
        return 'Este protocolo já foi desfeito em 08/12/2026.';
    }

    protected function tabelaDoRegistro(): string
    {
        return 'protocolos_reprodutivos';
    }

    protected function novoRegistro(): int
    {
        $this->n++;

        return $this->protocolo([$this->vaca(4000 + $this->n * 47)->id], '2026-12-01', "protocolo-novo-{$this->n}")->id;
    }

    private function etapas(int $protocolo): array
    {
        return DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->get()->keyBy('tipo')->all();
    }

    public function test_o_detalhe_guarda_os_animais_as_etapas_feitas_e_o_protocolo_e_as_etapas_ficam(): void
    {
        $vaca = $this->vaca(4161.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-12-01', 'protocolo-detalhe');
        $this->cumprir($protocolo->id, 'prostaglandina', '2026-12-02');
        $etapasAntes = DB::table('etapas_protocolo')->orderBy('id')->get()->map(fn ($e) => (array) $e)->all();

        $this->desfazerORegistro($protocolo->id, 'desfaz-detalhe')->assertStatus(201);

        $this->assertSame(
            ['animal_ids' => [$vaca->id], 'etapas_feitas' => [['tipo' => 'implante', 'dia' => '2026-12-01'], ['tipo' => 'prostaglandina', 'dia' => '2026-12-02']], 'interrompido_em' => null],
            json_decode((string) DB::table('desfazeres')->sole()->detalhe, true)
        );
        $this->assertSame($etapasAntes, DB::table('etapas_protocolo')->orderBy('id')->get()->map(fn ($e) => (array) $e)->all());
        $this->assertSame(1, ProtocoloReprodutivo::count());
    }

    public function test_o_protocolo_interrompido_pela_saida_tambem_se_desfaz(): void
    {
        $vaca = $this->vaca(4271.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-12-01', 'protocolo-interrompido');
        app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$vaca->id], 'raio', '2026-12-05', 'morte-do-protocolo');

        $this->desfazerORegistro($protocolo->id, 'desfaz-interrompido')->assertStatus(201);

        $detalhe = json_decode((string) DB::table('desfazeres')->sole()->detalhe, true);
        $this->assertSame('2026-12-05', $detalhe['interrompido_em']);
        $this->assertSame([['tipo' => 'implante', 'dia' => '2026-12-01']], $detalhe['etapas_feitas']);
    }

    public function test_o_protocolo_de_varios_animais_desfaz_inteiro(): void
    {
        $a = $this->vaca(4381.0);
        $b = $this->vaca(4491.0);
        $protocolo = $this->protocolo([$b->id, $a->id], '2026-12-02', 'protocolo-de-dois');

        $this->desfazerORegistro($protocolo->id, 'desfaz-de-dois')->assertStatus(201);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], json_decode((string) DB::table('desfazeres')->sole()->detalhe, true)['animal_ids']);
    }

    public function test_o_exame_contado_da_inseminacao_segura_e_as_etapas_feitas_nao_seguram(): void
    {
        $vaca = $this->vaca(4601.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-12-01', 'protocolo-preso');
        $this->cumprir($protocolo->id, 'prostaglandina', '2026-12-02');
        $this->desfazerORegistro($protocolo->id, 'controle-sem-exame')->assertStatus(201);

        $outra = $this->vaca(4711.0);
        $presa = $this->protocolo([$outra->id], '2026-11-20', 'protocolo-preso-2');
        $this->cumprir($presa->id, 'retirada_ia', '2026-11-29');
        $exame = $this->exame($outra->id, '2026-12-06', 'exame-da-inseminacao');
        $this->assertSame('inseminacao', $exame->base_parto);
        $antes = $this->retrato();

        $resposta = $this->desfazerORegistro($presa->id, 'desfaz-preso');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$outra->id} teve a prenhez conferida em 06/12/2026. Desfaça o exame antes.");
        $resposta->assertJsonPath('fato.tipo', 'confirmacao_prenhez');
        $resposta->assertJsonPath('fato.id', $exame->id);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(1, DB::table('desfazeres')->count());

        $this->desfazerPelaRota('confirmacoes-prenhez', $exame->id, 'desfaz-o-exame')->assertStatus(201);
        $this->desfazerORegistro($presa->id, 'desfaz-depois')->assertStatus(201);
    }

    public function test_o_exame_de_uma_das_vacas_do_protocolo_segura_o_protocolo_inteiro(): void
    {
        $a = $this->vaca(4821.0);
        $b = $this->vaca(4931.0);
        $protocolo = $this->protocolo([$a->id, $b->id], '2026-11-20', 'protocolo-de-duas');
        $this->cumprir($protocolo->id, 'retirada_ia', '2026-11-29');
        $exame = $this->exame($b->id, '2026-12-05', 'exame-da-segunda');

        $resposta = $this->desfazerORegistro($protocolo->id, 'desfaz-de-duas');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('fato.animal_id', $b->id);
        $resposta->assertJsonPath('fato.id', $exame->id);
    }

    public function test_a_inseminacao_no_mesmo_dia_de_outro_protocolo_da_vaca_sai_sem_prender(): void
    {
        $vaca = $this->vaca(5041.0);
        $um = $this->protocolo([$vaca->id], '2026-11-20', 'protocolo-dobro-1');
        $dois = $this->protocolo([$vaca->id], '2026-11-21', 'protocolo-dobro-2');
        $this->cumprir($um->id, 'retirada_ia', '2026-11-29');
        $this->cumprir($dois->id, 'retirada_ia', '2026-11-29');
        $this->exame($vaca->id, '2026-12-05', 'exame-do-dobro');

        $this->desfazerORegistro($dois->id, 'dobro-a')->assertStatus(201);
        $this->desfazerORegistro($um->id, 'dobro-b')->assertStatus(422);
    }

    public function test_o_exame_cuja_base_e_o_cio_nao_segura_o_protocolo(): void
    {
        $vaca = $this->vaca(5151.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-11-10', 'protocolo-antigo');
        $this->cumprir($protocolo->id, 'retirada_ia', '2026-11-19');
        $this->cio($vaca->id, $this->rufiao(8151.0)->id, '2026-11-25', 'cio-que-vence');
        $exame = $this->exame($vaca->id, '2026-12-05', 'exame-do-cio');
        $this->assertSame('cio', $exame->base_parto);

        $this->desfazerORegistro($protocolo->id, 'desfaz-protocolo-antigo')->assertStatus(201);
    }

    public function test_o_cumprir_etapa_recusa_depois_do_desfazer(): void
    {
        $vaca = $this->vaca(5261.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-12-01', 'protocolo-recusado');
        $this->desfazerORegistro($protocolo->id, 'desfaz-recusado')->assertStatus(201);
        $eventos = DB::table('eventos_dominio')->count();

        $resposta = $this->auth()->postJson("/api/protocolos-reprodutivos/{$protocolo->id}/etapas", ['tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-02']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Este protocolo já foi desfeito em 08/12/2026.');
        $this->assertNull($this->etapas($protocolo->id)['prostaglandina']->data_realizada);
        $this->assertSame($eventos, DB::table('eventos_dominio')->count());
    }

    public function test_a_saida_nao_fecha_nem_reabre_etapa_de_protocolo_desfeito(): void
    {
        // O desfeito antes da saída: a venda não o fecha.
        $vaca = $this->vaca(5371.0);
        $protocolo = $this->protocolo([$vaca->id], '2026-12-01', 'protocolo-antes-da-venda');
        $this->desfazerORegistro($protocolo->id, 'desfaz-antes')->assertStatus(201);
        app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$vaca->id], 5100.0, '2026-12-05', 'venda-antes');
        foreach ($this->etapas($protocolo->id) as $etapa) {
            $this->assertNull($etapa->nao_feita_em);
        }
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo->id)->value('interrompido_em'));

        // O desfeito depois da saída: anular a venda não reabre o que ela fechou nele.
        $outra = $this->vaca(5481.0);
        $fechado = $this->protocolo([$outra->id], '2026-12-02', 'protocolo-depois-da-venda');
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$outra->id], 5200.0, '2026-12-05', 'venda-depois')['venda'];
        $this->assertNotNull($this->etapas($fechado->id)['retirada_ia']->nao_feita_em);
        $this->desfazerORegistro($fechado->id, 'desfaz-depois')->assertStatus(201);
        app(VendaService::class)->anular($this->usuarioId, $venda->id, 'anula-venda-depois');
        $this->assertNotNull($this->etapas($fechado->id)['retirada_ia']->nao_feita_em, 'a etapa do protocolo desfeito não reabre');
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $fechado->id)->value('interrompido_em'));

        // O controle: o protocolo não desfeito reabre.
        $terceira = $this->vaca(5591.0);
        $aberto = $this->protocolo([$terceira->id], '2026-12-03', 'protocolo-controle');
        $vendaDela = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$terceira->id], 5300.0, '2026-12-05', 'venda-controle')['venda'];
        app(VendaService::class)->anular($this->usuarioId, $vendaDela->id, 'anula-venda-controle');
        $this->assertNull($this->etapas($aberto->id)['retirada_ia']->nao_feita_em);
    }
}
