<?php

namespace Tests\Feature\VerticalGta;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\Gta;
use App\Models\Venda;
use App\Services\Desfazer\DesfazerConclusaoGtaService;
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\VendaService;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.01, GT1, DE18, LSV2 a LSV10): cancelar a GTA emitida, desfazer a conclusão (uma vez), concluir de novo, e a
 * venda da GTA que só corrige o valor. Valores diferentes entre si (R3): o valor da GTA R$ 66.000,00 e o da correção R$ 64.820,00; os
 * quatro bois têm custos diferentes.
 */
class CancelarEDesfazerGtaTest extends TestCase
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

    private function gtas(): GtaService
    {
        return app(GtaService::class);
    }

    /** @return array{0: Gta, 1: list<int>} */
    private function gta(string $chave = 'gta-1', ?string $dia = null, float $valor = 66000.00, array $extra = []): array
    {
        $ids = [];
        foreach ([2100.0, 2237.5, 2310.25, 2495.75] as $custo) {
            $ids[] = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => $custo] + $extra)->id;
        }
        $gta = $this->gtas()->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', 4, $valor, ($dia ?? $this->dia(-9)).' 00:00:00', $chave)['gta'];

        return [$gta, $ids];
    }

    private function concluir(Gta $gta, ?string $dia = null, ?string $chave = null): array
    {
        return $this->gtas()->concluir($this->bruno, $gta->id, $dia ?? $this->dia(-3), $chave);
    }

    private function desfazer(Gta $gta, string $chave = 'desf-1'): array
    {
        return app(DesfazerConclusaoGtaService::class)->desfazer($this->bruno, $gta->id, $chave);
    }

    // ---- cancelar a emitida -----------------------------------------------------------------------------------------

    public function test_cancelar_leva_o_motivo_solta_os_animais_e_deixa_o_evento_com_quem_fez(): void
    {
        [$gta, $ids] = $this->gta();

        $this->recusado(fn () => $this->gtas()->cancelar($this->bruno, $gta->id, '', 'canc-0'), 'Escreva o motivo do cancelamento.');
        $this->recusado(fn () => $this->gtas()->cancelar($this->bruno, $gta->id, str_repeat('m', 121), 'canc-0'), 'O motivo pode ter no máximo 120 letras.');
        $this->assertSame('emitida', $gta->fresh()->status);

        $r = $this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-1');

        $this->assertFalse($r['reenvio_detectado']);
        $g = $gta->fresh();
        $this->assertSame('cancelada', $g->status);
        $this->assertSame('duplicada', $g->motivo_cancelamento);
        $this->assertNotNull($g->cancelada_em);
        $this->assertNull($g->venda_id);
        $evento = $this->eventos('gta_cancelada')->first();
        $this->assertSame('canc-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->bruno, (int) $evento->usuario_id);

        // Os animais ficam livres: saem por outra GTA ou por uma venda direta.
        app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$ids[0]], 4100.00, $this->hoje().' 08:00:00', 'venda-livre');
        $this->assertSame('vendido', Animal::findOrFail($ids[0])->status);
    }

    public function test_cancelar_duas_vezes_com_a_mesma_chave_e_reenvio_e_com_outra_e_recusado(): void
    {
        [$gta] = $this->gta();
        $this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-1');

        $this->assertTrue($this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-1')['reenvio_detectado']);
        $this->recusado(fn () => $this->gtas()->cancelar($this->bruno, $gta->id, 'outra', 'canc-2'), 'Esta GTA já foi cancelada em '.$this->br($this->hoje()).'.');
        $this->assertCount(1, $this->eventos('gta_cancelada'));
        // A cancelada não conclui.
        $this->recusado(fn () => $this->concluir($gta));
    }

    public function test_o_cancelar_que_esperou_a_trava_com_a_mesma_chave_e_o_reenvio_e_nao_a_recusa_de_ja_cancelada(): void
    {
        [$gta] = $this->gta();
        $this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-corrida');

        // O reenvio em sequência. A corrida de verdade (o segundo pedido espera a trava e acha o evento do primeiro dentro da transação)
        // é a mesma conferência feita sob a trava; ela só se prova com dois processos (MySQL).
        $r = $this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-corrida');
        $this->assertTrue($r['reenvio_detectado']);

        // O controle: outra chave cai na recusa de "já cancelada".
        $this->recusado(fn () => $this->gtas()->cancelar($this->bruno, $gta->id, 'duplicada', 'canc-outra'), 'Esta GTA já foi cancelada em '.$this->br($this->hoje()).'.');
        $this->assertCount(1, $this->eventos('gta_cancelada'));
    }

    public function test_a_gta_concluida_dias_depois_da_emissao_segura_o_desfazer_do_fato_do_meio(): void
    {
        [$gta, $ids] = $this->gta('gta-meio', $this->dia(-9));
        $this->concluir($gta, $this->dia(-5));

        // Um fato de 3 dias depois da emissão e antes da conclusão: a GTA ainda não valia nele; um fato de antes da emissão também não é segurado.
        $this->assertNull(FatoQueSegura::primeiro($ids, $this->dia(-4)));
        $fato = FatoQueSegura::primeiro($ids, $this->dia(-6));
        $this->assertSame('gta', $fato['tipo'], 'a GTA concluída segura o fato anterior à conclusão, mesmo depois da emissão');
        $this->assertSame($this->dia(-5), $fato['data']);
        $this->assertSame("Não dá para desfazer: o boi nº {$ids[0]} foi vendido pela GTA de ".$this->br($this->dia(-9)).'. Desfaça a conclusão da GTA antes.', FraseDoFato::de($fato), 'a frase mostra o dia da emissão (-9), não o da conclusão (-5)');

        // O controle: sem a conclusão (GTA emitida e não concluída), segura pelo dia da emissão.
        [$aberta, $idsAbertos] = $this->gta('gta-aberta-meio', $this->dia(-8));
        $this->assertSame($this->dia(-8), FatoQueSegura::primeiro($idsAbertos, $this->dia(-10))['data']);
        $this->assertNull(FatoQueSegura::primeiro($idsAbertos, $this->dia(-7)));
    }

    public function test_a_gta_concluida_nao_se_cancela_e_manda_desfazer_a_conclusao(): void
    {
        [$gta] = $this->gta();
        $this->concluir($gta);

        $this->recusado(fn () => $this->gtas()->cancelar($this->bruno, $gta->id, 'engano', 'canc-1'), 'Não dá para cancelar: esta GTA já foi concluída. Desfaça a conclusão antes.');
        $this->assertSame('concluida', $gta->fresh()->status);
    }

    // ---- desfazer a conclusão ---------------------------------------------------------------------------------------

    public function test_desfazer_a_conclusao_anula_a_venda_traz_os_animais_de_volta_e_reabre_a_gta(): void
    {
        [$gta, $ids] = $this->gta();
        $this->concluir($gta, $this->dia(-3), 'clique-1');
        $vendaId = $gta->fresh()->venda_id;

        $r = $this->desfazer($gta, 'desf-1');

        $this->assertFalse($r['reenvio_detectado']);
        $g = $gta->fresh();
        $this->assertSame('emitida', $g->status);
        $this->assertNull($g->venda_id);
        $this->assertNull($g->data_conclusao);
        foreach ($ids as $id) {
            $a = Animal::findOrFail($id);
            $this->assertSame('ativo', $a->status);
            $this->assertNull($a->data_saida);
        }
        // A venda foi anulada pelo caminho do anular (uma anulação nova, de zero animais e R$ 0,00).
        $anulacao = Venda::where('venda_original_id', $vendaId)->firstOrFail();
        $this->assertTrue((bool) $anulacao->anulacao);
        $this->assertSame('desf-1:venda', $anulacao->chave_idempotencia);
        $this->assertSame([], $anulacao->animal_ids);

        $linha = Desfazer::where('tipo', 'gta_conclusao')->where('registro_id', $gta->id)->firstOrFail();
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame($this->bruno, (int) $linha->usuario_id);
        $this->assertSame($vendaId, $linha->detalhe['venda_id']);
        $this->assertSame($this->dia(-3), $linha->detalhe['dia_da_conclusao']);
        $evento = $this->eventos('gta_conclusao_desfeita')->first();
        $this->assertSame('desf-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->bruno, (int) $evento->usuario_id);

        // A leitura traz a linha "Conclusão de … desfeita em … por …".
        $lido = $this->auth()->getJson("/api/gtas/{$gta->id}")->assertOk()->json('gta');
        $this->assertSame(['em' => $this->hoje(), 'por' => 'Bruno Costa', 'dia_da_conclusao' => $this->dia(-3)], $lido['conclusao_desfeita']);
        $this->assertNull($lido['concluida_no_dia']);
    }

    public function test_o_reenvio_do_desfazer_com_a_mesma_chave_nao_grava_de_novo_e_outra_chave_cai_na_regra_do_uma_vez(): void
    {
        [$gta] = $this->gta();
        $this->concluir($gta);
        $this->desfazer($gta, 'desf-1');

        $this->assertTrue($this->desfazer($gta, 'desf-1')['reenvio_detectado']);
        $this->assertSame(1, Desfazer::where('tipo', 'gta_conclusao')->count());
        $this->recusado(
            fn () => $this->desfazer($gta, 'desf-2'),
            'Não dá para desfazer de novo: a conclusão desta GTA já foi desfeita uma vez, em '.$this->br($this->hoje()).'. Para acertar o valor, use "Corrigir o valor" na venda.',
        );
    }

    public function test_a_gta_reaberta_conclui_de_novo_com_a_venda_2_e_o_evento_da_segunda_conclusao(): void
    {
        [$gta, $ids] = $this->gta('gta-1');
        $this->concluir($gta, $this->dia(-3), 'clique-1');
        $primeiraVenda = $gta->fresh()->venda_id;
        $this->desfazer($gta, 'desf-1');

        $this->concluir($gta, $this->dia(-1), 'clique-2');

        $g = $gta->fresh();
        $this->assertSame('concluida', $g->status);
        $this->assertNotSame($primeiraVenda, $g->venda_id);
        $venda = Venda::findOrFail($g->venda_id);
        $this->assertSame('gta-1:venda-2', $venda->chave_idempotencia);
        $this->assertSame($this->dia(-1), $this->diaDe($venda->data_venda));
        $this->assertSame($ids, $venda->animal_ids);
        $chaves = $this->eventos('gta_concluida')->pluck('chave_idempotencia')->all();
        $this->assertSame(['gta-1:evento', 'gta-1:conclusao-2:evento'], $chaves);
        // A venda de antes não muda (INV-026): a primeira continua com a chave dela.
        $this->assertSame('gta-1:venda', Venda::findOrFail($primeiraVenda)->chave_idempotencia);

        // A segunda conclusão não se desfaz mais.
        $this->recusado(fn () => $this->desfazer($gta, 'desf-3'));
        $this->assertSame('concluida', $gta->fresh()->status);
    }

    public function test_o_concluir_atrasado_com_a_chave_da_primeira_conclusao_nao_conclui_depois_do_desfazer(): void
    {
        [$gta, $ids] = $this->gta();
        $this->concluir($gta, $this->dia(-3), 'clique-1');
        $this->desfazer($gta, 'desf-1');
        $vendas = Venda::count();

        $atrasado = $this->concluir($gta, $this->dia(-3), 'clique-1');

        $this->assertTrue($atrasado['reenvio_detectado']);
        $this->assertSame('emitida', $gta->fresh()->status);
        $this->assertSame($vendas, Venda::count());
        $this->assertSame(4, Animal::whereIn('id', $ids)->where('status', 'ativo')->count());

        // O controle: sem a chave (o site de hoje), o toque novo conclui.
        $this->gtas()->concluir($this->bruno, $gta->id, $this->dia(-2));
        $this->assertSame('concluida', $gta->fresh()->status);
    }

    public function test_o_desfazer_com_parcela_a_prazo_recebida_noutro_dia_e_recusado_com_o_fato_da_parcela(): void
    {
        [$gta, $ids] = $this->gta();
        $this->concluir($gta, $this->dia(-5));
        $venda = Venda::findOrFail($gta->fresh()->venda_id);
        // A parcela a prazo da venda, recebida em outro dia que o da venda.
        $parcela = FormaPagamento::whereIn('obrigacao_financeira_id', DB::table('obrigacoes_financeiras')->where('venda_id', $venda->id)->pluck('id'))->firstOrFail();
        $parcela->update(['pago_em' => $this->dia(-2)]);
        $antes = $this->retrato();

        try {
            $this->desfazer($gta);
            $this->fail('devia ser recusado');
        } catch (RecusaPorFato $e) {
            $this->assertSame('Não dá para desfazer: a venda desta GTA tem a 1ª parcela recebida em '.$this->br($this->dia(-2)).'.', $e->getMessage());
            $this->assertSame(['tipo' => 'forma_pagamento', 'id' => $parcela->id, 'animal_id' => null, 'data' => $this->dia(-2)], $e->fato);
        }

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('concluida', $gta->fresh()->status);
        $this->assertSame(0, Desfazer::where('tipo', 'gta_conclusao')->count());

        // O controle: recebida no dia da venda, em dinheiro, o desfazer passa.
        $parcela->update(['pago_em' => $this->dia(-5)]);
        $this->desfazer($gta, 'desf-2');
        $this->assertSame('emitida', $gta->fresh()->status);
    }

    public function test_o_piquete_arquivado_recusa_o_desfazer_com_o_verbo_da_conclusao(): void
    {
        $piquete = $this->piquete('Embarque');
        [$gta] = $this->gta('gta-1', null, 66000.00, ['piquete_id' => $piquete]);
        $this->concluir($gta);
        DB::table('piquetes')->where('id', $piquete)->update(['arquivado_em' => now()]);

        $frase = $this->recusado(fn () => $this->desfazer($gta));

        $this->assertStringEndsWith('antes de desfazer a conclusão.', $frase);
        $this->assertStringContainsString('que está arquivado: reative o ', $frase);
        $this->assertSame('concluida', $gta->fresh()->status);
    }

    public function test_o_animal_que_morreu_depois_da_emissao_impede_a_conclusao_com_a_frase_da_gta(): void
    {
        [$gta, $ids] = $this->gta();
        app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$ids[2]], 'raio', $this->dia(-5).' 09:00:00', 'morte-gta');
        $antes = $this->retrato();

        $this->recusado(
            fn () => $this->concluir($gta),
            "Não dá para concluir: o boi nº {$ids[2]} morreu em ".$this->br($this->dia(-5)).'. Cancele esta GTA e emita outra sem ele.',
        );
        $this->assertSame($antes, $this->retrato());

        $sumido = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto'])->id;
        $gta2 = $this->gtas()->registrar($this->bruno, $this->fazenda, [$sumido], 'Frigorífico Pantanal', 1, 3200.00, $this->dia(-6).' 00:00:00', 'gta-2')['gta'];
        app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$sumido], 'desaparecido', $this->dia(-4).' 09:00:00', 'sumico-gta', 'sumico');
        $this->recusado(fn () => $this->concluir($gta2), "Não dá para concluir: a vaca nº {$sumido} sumiu em ".$this->br($this->dia(-4)).'. Cancele esta GTA e emita outra sem ela.');
    }

    // ---- a venda da GTA: só o valor ---------------------------------------------------------------------------------

    public function test_a_venda_da_gta_nao_se_anula_nem_tem_os_animais_corrigidos_mas_o_valor_sim(): void
    {
        [$gta, $ids] = $this->gta('gta-1', $this->dia(-9), 66000.00);
        $this->concluir($gta, $this->dia(-3));
        $venda = Venda::findOrFail($gta->fresh()->venda_id);
        $frase = 'Feita pela GTA de '.$this->br($this->dia(-9)).': para tirar animais ou desfazer, abra a GTA.';

        $this->recusado(fn () => app(VendaService::class)->anular($this->bruno, $venda->id, 'anula-gta'), $frase);
        $this->recusado(fn () => app(VendaService::class)->corrigir($this->bruno, $venda->id, array_slice($ids, 0, 3), 49000.00, 'corrige-animais'), $frase);
        $this->assertSame('concluida', $gta->fresh()->status);
        $this->assertSame(0, Venda::where('venda_original_id', $venda->id)->count());

        // "Corrigir o valor": os mesmos animais, outro valor.
        $corrigida = app(VendaService::class)->corrigir($this->bruno, $venda->id, array_reverse($ids), 64820.00, 'corrige-valor')['venda'];
        $this->assertSame('64820.00', (string) $corrigida->valor_bruto);
        $this->assertEqualsCanonicalizing($ids, $corrigida->animal_ids);

        // A leitura da GTA mostra o valor corrigido (R$ 64.820,00; era R$ 66.000,00).
        $lido = $this->auth()->getJson("/api/gtas/{$gta->id}")->assertOk()->json('gta');
        $this->assertSame(['atual' => '64820.00', 'era' => '66000.00'], $lido['valor_corrigido']);

        // E o desfazer da conclusão anula a versão atual da cadeia, não só a primeira.
        $this->desfazer($gta);
        $this->assertSame('emitida', $gta->fresh()->status);
        $this->assertTrue((bool) Venda::where('venda_original_id', $corrigida->id)->firstOrFail()->anulacao);
        $this->assertSame(4, Animal::whereIn('id', $ids)->where('status', 'ativo')->count());
    }

    public function test_a_venda_anulada_pelo_desfazer_continua_no_canal_gta(): void
    {
        [$gta] = $this->gta();
        $this->concluir($gta);
        $this->desfazer($gta);

        $vendas = $this->auth()->getJson("/api/vendas?fazenda_id={$this->fazenda}")->assertOk()->json('vendas');

        $this->assertCount(1, $vendas);
        $this->assertSame('gta', $vendas[0]['canal'], 'sem o acerto, a venda anulada voltaria a "Venda direta"');
        $this->assertSame('Frigorífico Pantanal', $vendas[0]['destino'] ?? 'Frigorífico Pantanal');
    }

    public function test_a_gta_concluida_segura_o_desfazer_de_uma_compra_com_a_frase_da_gta_mesmo_no_dia_da_emissao(): void
    {
        [$gta, $ids] = $this->gta('gta-1', $this->dia(-4));
        $this->concluir($gta, $this->dia(-4));

        $fato = FatoQueSegura::primeiro($ids, $this->dia(-10));

        $this->assertSame('gta', $fato['tipo'], 'a venda da GTA não segura sozinha: a GTA concluída já segura');
        $this->assertSame(
            "Não dá para desfazer: o boi nº {$ids[0]} foi vendido pela GTA de ".$this->br($this->dia(-4)).'. Desfaça a conclusão da GTA antes.',
            FraseDoFato::de($fato),
        );

        // O controle: a venda direta no mesmo dia segura como "venda" ("Anule a venda antes.").
        $livre = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto'])->id;
        app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$livre], 3100.00, $this->dia(-4).' 08:00:00', 'venda-direta-mesmo-dia');
        $direta = FatoQueSegura::primeiro([$livre], $this->dia(-10));
        $this->assertSame('venda', $direta['tipo']);
        $this->assertStringEndsWith('Anule a venda antes.', FraseDoFato::de($direta));

        // E a GTA emitida (ainda não concluída) segura com a frase de sempre.
        [$aberta, $idsAbertos] = $this->gta('gta-aberta', $this->dia(-2));
        $emitida = FatoQueSegura::primeiro($idsAbertos, $this->dia(-10));
        $this->assertSame('gta', $emitida['tipo']);
        $this->assertStringEndsWith('está na GTA de '.$this->br($this->dia(-2)).'. Cancele a GTA antes.', FraseDoFato::de($emitida));
    }

    // ---- pelo HTTP --------------------------------------------------------------------------------------------------

    public function test_pelo_http_cancelar_e_desfazer_a_conclusao_e_as_leituras(): void
    {
        [$gta] = $this->gta('gta-http');
        $this->auth()->postJson("/api/gtas/{$gta->id}/cancelar", ['chave_idempotencia' => 'c1'])->assertStatus(422)->assertJsonPath('errors.motivo.0', 'Escreva o motivo do cancelamento.');
        $this->auth()->postJson("/api/gtas/{$gta->id}/cancelar", ['motivo' => 'duplicada', 'chave_idempotencia' => 'c1'])->assertStatus(201)->assertJsonPath('gta.status', 'cancelada');
        $this->auth()->postJson("/api/gtas/{$gta->id}/cancelar", ['motivo' => 'duplicada', 'chave_idempotencia' => 'c1'])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $lista = $this->auth()->getJson("/api/gtas?fazenda_id={$this->fazenda}")->assertOk()->json('gtas');
        $this->assertSame(['em' => $this->hoje(), 'por' => 'Bruno Costa', 'motivo' => 'duplicada'], $lista[0]['cancelada']);
        $this->assertSame('4 bois', $lista[0]['resumo']);

        [$outra] = $this->gta('gta-http-2', $this->dia(-8), 59000.00);
        $this->auth()->postJson("/api/gtas/{$outra->id}/concluir", ['data' => $this->dia(-2), 'chave_idempotencia' => 'k1'])->assertOk();
        $this->auth()->postJson("/api/gtas/{$outra->id}/desfazer-conclusao", ['chave_idempotencia' => 'd1'])->assertStatus(201)->assertJsonPath('gta.status', 'emitida');
        $this->auth()->postJson("/api/gtas/{$outra->id}/desfazer-conclusao", ['chave_idempotencia' => 'd1'])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->auth()->postJson("/api/gtas/{$outra->id}/desfazer-conclusao", ['chave_idempotencia' => 'd2'])->assertStatus(422);
        $this->auth()->postJson("/api/gtas/{$outra->id}/desfazer-conclusao", [])->assertStatus(422);
    }
}
