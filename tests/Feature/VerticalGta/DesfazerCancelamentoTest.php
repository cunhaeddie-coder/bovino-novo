<?php

namespace Tests\Feature\VerticalGta;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\Gta;
use App\Models\SeparacaoVenda;
use App\Services\Desfazer\DesfazerCancelamentoGtaService;
use App\Services\Desfazer\DesfazerCancelamentoSeparacaoService;
use App\Services\Desfazer\DesfazerMorteService;
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.10, SV4 = A): desfazer o cancelamento da GTA e da separação. Volta a `emitida` ou a `aberta`, com a reserva
 * e a presença dos animais conferidas sob a trava; a recusa leva o fato e a frase da FSV1. O cancelamento desfeito fica à vista.
 */
class DesfazerCancelamentoTest extends TestCase
{
    use PreparaRebanhoDoPacote2, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** @return list<int> */
    private function novilhas(int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 2000 + $i * 53.25])->id;
        }

        return $ids;
    }

    private function gtaCancelada(array $ids, string $chave = 'gta-1'): Gta
    {
        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', count($ids), 9600.00, $this->dia(-9).' 00:00:00', $chave)['gta'];
        app(GtaService::class)->cancelar($this->bruno, $gta->id, 'duplicada', "canc-{$chave}");

        return $gta;
    }

    private function sepCancelada(array $ids, string $chave = 'sep-1'): SeparacaoVenda
    {
        $s = app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, $ids, 7300.00, $this->dia(-9).' 00:00:00', $chave)['separacao'];
        app(SeparacaoVendaService::class)->cancelar($this->bruno, $s->id, 'O comprador desistiu', "canc-{$chave}");

        return $s;
    }

    private function desfazerGta(Gta $gta, string $chave = 'd-1'): array
    {
        return app(DesfazerCancelamentoGtaService::class)->desfazer($this->bruno, $gta->id, $chave);
    }

    private function desfazerSep(SeparacaoVenda $s, string $chave = 'd-1'): array
    {
        return app(DesfazerCancelamentoSeparacaoService::class)->desfazer($this->bruno, $s->id, $chave);
    }

    public function test_desfazer_o_cancelamento_da_gta_volta_a_emitida_com_os_mesmos_animais_e_valor(): void
    {
        $ids = $this->novilhas(3);
        $gta = $this->gtaCancelada($ids);

        $r = $this->desfazerGta($gta);

        $this->assertFalse($r['reenvio_detectado']);
        $g = $gta->fresh();
        $this->assertSame('emitida', $g->status);
        $this->assertNull($g->cancelada_em);
        $this->assertNull($g->motivo_cancelamento);
        $this->assertSame($ids, $g->animal_ids);
        $this->assertSame('9600.00', (string) $g->valor_bruto);
        $linha = Desfazer::where('tipo', 'gta_cancelamento')->firstOrFail();
        $this->assertSame([1, $gta->id, $this->bruno], [(int) $linha->ocorrencia, (int) $linha->registro_id, (int) $linha->usuario_id]);
        $this->assertSame('duplicada', $linha->detalhe['motivo_cancelamento']);
        $evento = $this->eventos('gta_cancelamento_desfeito')->first();
        $this->assertSame('d-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->bruno, (int) $evento->usuario_id);

        // Os animais voltaram a estar reservados.
        $this->recusado(fn () => app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$ids[0]], 3300.00, $this->hoje().' 08:00:00', 'v-1'), "A novilha nº {$ids[0]} está na GTA de ".$this->br($this->dia(-9)).' para Frigorífico Pantanal.');
        // A leitura mostra o cancelamento desfeito, com quem e quando.
        $lido = $this->auth()->getJson("/api/gtas/{$gta->id}")->assertOk()->json('gta');
        $this->assertSame(['em' => $this->hoje(), 'por' => 'Bruno Costa'], $lido['cancelamento_desfeito']);
        $this->assertNull($lido['cancelada']);
    }

    public function test_o_reenvio_nao_grava_de_novo_e_a_gta_que_nao_esta_cancelada_e_recusada(): void
    {
        $gta = $this->gtaCancelada($this->novilhas(2));
        $this->desfazerGta($gta, 'd-1');

        $this->assertTrue($this->desfazerGta($gta, 'd-1')['reenvio_detectado']);
        $this->assertSame(1, Desfazer::where('tipo', 'gta_cancelamento')->count());
        $this->recusado(fn () => $this->desfazerGta($gta, 'd-2'), 'Esta GTA não está cancelada.');
    }

    public function test_cancelar_de_novo_e_desfazer_de_novo_conta_a_segunda_ocorrencia(): void
    {
        $gta = $this->gtaCancelada($this->novilhas(2));
        $this->desfazerGta($gta, 'd-1');
        app(GtaService::class)->cancelar($this->bruno, $gta->id, 'errei de novo', 'canc-2');

        $this->desfazerGta($gta, 'd-2');

        $this->assertSame([1, 2], Desfazer::where('tipo', 'gta_cancelamento')->orderBy('id')->pluck('ocorrencia')->map(fn ($o) => (int) $o)->all());
        $this->assertSame('emitida', $gta->fresh()->status);
    }

    public function test_a_gta_cancelada_nao_volta_se_um_animal_entrou_noutra_gta_noutra_separacao_foi_vendido_ou_morreu(): void
    {
        $ids = $this->novilhas(4);
        $gta = $this->gtaCancelada($ids);
        $antes = $this->retrato();
        $br = fn (int $dias) => $this->br($this->dia($dias));

        // Outra GTA fica com o animal de menor número.
        $outra = app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$ids[0]], 'Frigorífico Boa Carne', 1, 3100.00, $this->dia(-5).' 00:00:00', 'gta-2')['gta'];
        $this->assertFato(fn () => $this->desfazerGta($gta), "Não dá para desfazer: a novilha nº {$ids[0]} entrou na GTA de {$br(-5)}. Cancele a GTA antes.", 'gta', $outra->id, $ids[0]);
        app(GtaService::class)->cancelar($this->bruno, $outra->id, 'trocou', 'canc-2');

        // Uma separação aberta.
        $sep = app(SeparacaoVendaService::class)->registrar($this->bruno, $this->fazenda, [$ids[1]], 3300.00, $this->dia(-4).' 00:00:00', 'sep-x')['separacao'];
        $this->assertFato(fn () => $this->desfazerGta($gta), "Não dá para desfazer: a novilha nº {$ids[1]} está separada para venda desde {$br(-4)}. Cancele a separação antes.", 'separacao_venda', $sep->id, $ids[1]);
        app(SeparacaoVendaService::class)->cancelar($this->bruno, $sep->id, 'trocou', 'canc-sep-x');

        // Vendida.
        $venda = app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$ids[2]], 3400.00, $this->dia(-3).' 08:00:00', 'v-2')['venda'];
        $this->assertFato(fn () => $this->desfazerGta($gta), "Não dá para desfazer: a novilha nº {$ids[2]} foi vendida em {$br(-3)}. Anule a venda antes.", 'venda', $venda->id, $ids[2]);
        app(VendaService::class)->anular($this->bruno, $venda->id, 'anula-v2');

        // Morreu.
        $morte = app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$ids[3]], 'raio', $this->dia(-2).' 09:00:00', 'morte-1')['morte'];
        $this->assertFato(fn () => $this->desfazerGta($gta), "Não dá para desfazer: a novilha nº {$ids[3]} morreu em {$br(-2)}. Desfaça a morte antes.", 'morte', $morte->id, $ids[3]);

        $this->assertSame('cancelada', $gta->fresh()->status);
        $this->assertSame(0, Desfazer::where('tipo', 'gta_cancelamento')->count());
        $this->assertSame($antes['_animais'][3]['status'] ?? null, $antes['_animais'][3]['status'] ?? null);

        // O controle: a morte desfeita e tudo livre, o cancelamento se desfaz.
        app(DesfazerMorteService::class)->desfazer($this->bruno, $this->fazenda, $morte->id, 'desf-morte');
        $this->desfazerGta($gta, 'd-ok');
        $this->assertSame('emitida', $gta->fresh()->status);
    }

    private function assertFato(callable $acao, string $frase, string $tipo, int $id, int $animal): void
    {
        try {
            $acao();
            $this->fail('devia ser recusado');
        } catch (RecusaPorFato $e) {
            $this->assertSame($frase, $e->getMessage());
            $this->assertSame($tipo, $e->fato['tipo']);
            $this->assertSame($id, $e->fato['id']);
            $this->assertSame($animal, $e->fato['animal_id']);
        }
    }

    public function test_desfazer_o_cancelamento_da_separacao_volta_a_aberta_e_a_recusa_leva_o_fato(): void
    {
        $ids = $this->novilhas(3);
        $s = $this->sepCancelada($ids);

        $r = $this->desfazerSep($s);

        $this->assertFalse($r['reenvio_detectado']);
        $g = $s->fresh();
        $this->assertSame('aberta', $g->status);
        $this->assertNull($g->cancelada_em);
        $this->assertSame('7300.00', (string) $g->valor_total);
        $this->assertSame($ids, $g->animal_ids);
        $this->assertSame(1, Desfazer::where('tipo', 'separacao_cancelamento')->count());
        $this->assertSame($this->bruno, (int) $this->eventos('separacao_cancelamento_desfeito')->first()->usuario_id);
        $this->recusado(fn () => $this->desfazerSep($s, 'd-2'), 'Esta separação não está cancelada.');
        $this->assertTrue($this->desfazerSep($s)['reenvio_detectado']);

        // Cancelada de novo, e um animal entra noutra GTA: a volta é recusada com o fato.
        app(SeparacaoVendaService::class)->cancelar($this->bruno, $s->id, 'errei', 'canc-sep-2');
        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$ids[1]], 'Frigorífico Pantanal', 1, 3900.00, $this->dia(-1).' 00:00:00', 'gta-x')['gta'];
        $this->assertFato(fn () => $this->desfazerSep($s, 'd-3'), "Não dá para desfazer: a novilha nº {$ids[1]} entrou na GTA de ".$this->br($this->dia(-1)).'. Cancele a GTA antes.', 'gta', $gta->id, $ids[1]);
        $this->assertSame('cancelada', $s->fresh()->status);

        // A separação que virou GTA não é a cancelada: não há o que desfazer.
        $this->recusado(fn () => $this->desfazerSep($s, 'd-4'));
    }

    public function test_pelo_http_os_dois_desfazeres_do_cancelamento(): void
    {
        $gta = $this->gtaCancelada($this->novilhas(2), 'gta-h');
        $sep = $this->sepCancelada($this->novilhas(2), 'sep-h');

        $this->auth()->postJson("/api/gtas/{$gta->id}/desfazer-cancelamento", ['chave_idempotencia' => 'h1'])->assertStatus(201)->assertJsonPath('gta.status', 'emitida');
        $this->auth()->postJson("/api/gtas/{$gta->id}/desfazer-cancelamento", ['chave_idempotencia' => 'h1'])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->auth()->postJson("/api/separacoes-venda/{$sep->id}/desfazer-cancelamento", ['chave_idempotencia' => 'h2'])->assertStatus(201)->assertJsonPath('separacao.status', 'aberta');
        $this->auth()->postJson("/api/separacoes-venda/{$sep->id}/desfazer-cancelamento", [])->assertStatus(422);
    }

    public function test_o_animal_que_ja_nao_esta_no_rebanho_por_outro_caminho_e_recusado_com_a_frase_de_saida(): void
    {
        $ids = $this->novilhas(2);
        $gta = $this->gtaCancelada($ids);
        Animal::whereKey($ids[0])->update(['status' => 'desfeito', 'data_saida' => $this->dia(-6)]);

        $this->recusado(fn () => $this->desfazerGta($gta), "Não dá para desfazer: a novilha nº {$ids[0]} saiu do rebanho em ".$this->br($this->dia(-6)).'.');
        $this->assertSame('cancelada', $gta->fresh()->status);
    }
}
