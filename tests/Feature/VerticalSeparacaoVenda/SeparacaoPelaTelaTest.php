<?php

namespace Tests\Feature\VerticalSeparacaoVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Gta;
use App\Models\SeparacaoVenda;
use App\Models\Venda;
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.01, DE18, DE8, SP1, LSV1 a LSV13; SV1 a SV6 = A): a separação para venda pela tela. Separar confere os
 * animais sob a trava; concluir leva o dia, quem saiu e o valor final (a venda nasce corrigível e anulável); cancelar leva o motivo.
 * Os valores são diferentes entre si (R3): 15 separadas, 14 que saem; combinado R$ 41.250,00, final R$ 38.500,50, corrigido R$ 37.900,25.
 */
class SeparacaoPelaTelaTest extends TestCase
{
    use PreparaRebanhoDoPacote2, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function servico(): SeparacaoVendaService
    {
        return app(SeparacaoVendaService::class);
    }

    /** @return list<int> novilhas com custos diferentes entre si */
    private function novilhas(int $quantidade, float $custoBase = 2000): array
    {
        $ids = [];
        for ($i = 0; $i < $quantidade; $i++) {
            $ids[] = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => $custoBase + $i * 37.5])->id;
        }

        return $ids;
    }

    private function separar(array $ids, float $valor = 41250.00, ?string $dia = null, ?string $comprador = 'João Pereira', string $chave = 'sep-1'): SeparacaoVenda
    {
        return $this->servico()->registrar($this->bruno, $this->fazenda, $ids, $valor, ($dia ?? $this->dia(-9)).' 00:00:00', $chave, $comprador)['separacao'];
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    public function test_separar_grava_o_dia_o_comprador_e_o_evento_com_quem_fez(): void
    {
        $ids = $this->novilhas(15);

        $resultado = $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 41250.00, $this->dia(-9).' 14:35:00', 'sep-um', '  João Pereira ');

        $this->assertFalse($resultado['reenvio_detectado']);
        $s = $resultado['separacao']->fresh();
        $this->assertSame('aberta', $s->status);
        $this->assertSame($this->dia(-9).' 00:00:00', $s->data_separacao->format('Y-m-d H:i:s'), 'grava o dia às 00:00:00');
        $this->assertSame('João Pereira', $s->comprador);
        $this->assertSame($ids, $s->animal_ids);
        $this->assertSame('41250.00', (string) $s->valor_total);

        $evento = $this->eventos('separacao_venda_registrada')->first();
        $this->assertNotNull($evento);
        $this->assertSame('sep-um:separacao:evento', $evento->chave_idempotencia);
        $this->assertSame($this->bruno, (int) $evento->usuario_id);
        $this->assertSame($s->id, $evento->payload['separacao_venda_id']);

        // Os animais continuam no rebanho para todo o resto (SP1).
        $this->assertSame(15, Animal::whereIn('id', $ids)->where('status', 'ativo')->count());
    }

    public function test_o_reenvio_do_separar_responde_reenvio_e_nao_grava_duas(): void
    {
        $ids = $this->novilhas(3);
        $primeira = $this->separar($ids, 9000.00, null, null, 'sep-r');
        $segunda = $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 9000.00, $this->dia(-9).' 00:00:00', 'sep-r');

        $this->assertTrue($segunda['reenvio_detectado']);
        $this->assertSame($primeira->id, $segunda['separacao']->id);
        $this->assertSame(1, SeparacaoVenda::count());
        $this->assertCount(1, $this->eventos('separacao_venda_registrada'));
    }

    public function test_separar_so_aceita_animal_ativo_da_fazenda_e_livre_sem_efeito_na_recusa(): void
    {
        $ids = $this->novilhas(3);
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $deFora = Animal::create(['fazenda_id' => $outra, 'lote_id' => null, 'custo_aquisicao' => 2900, 'status' => 'ativo'])->id;
        $vendido = $this->animal(['status' => 'vendido', 'data_saida' => $this->dia(-30)])->id;
        $antes = $this->retrato() + ['separacoes' => SeparacaoVenda::count()];

        foreach ([[$deFora], [$vendido], [$ids[0], $deFora]] as $pedido) {
            $this->recusado(fn () => $this->servico()->registrar($this->bruno, $this->fazenda, $pedido, 5000.00, $this->dia(-1).' 00:00:00', 'sep-ruim'));
        }
        $this->recusado(fn () => $this->servico()->registrar($this->bruno, $this->fazenda, [$ids[0], $ids[0]], 5000.00, $this->dia(-1).' 00:00:00', 'sep-dobro'), 'A separação não aceita o mesmo animal duas vezes.');
        $this->assertSame($antes, $this->retrato() + ['separacoes' => SeparacaoVenda::count()]);
    }

    public function test_separar_recusa_o_dia_depois_de_hoje_o_valor_zero_e_o_nome_comprido(): void
    {
        $ids = $this->novilhas(2);

        $this->recusado(fn () => $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 5000.00, $this->dia(1).' 00:00:00', 'sep-futura'), 'A data não pode ser depois de hoje.');
        $this->recusado(fn () => $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 0, $this->dia(-1).' 00:00:00', 'sep-zero'), 'O valor combinado tem de ser maior que zero.');
        $this->recusado(fn () => $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 5000.00, $this->dia(-1).' 00:00:00', 'sep-nome', str_repeat('a', 81)), 'O nome de quem compra pode ter no máximo 80 letras.');
        $this->assertSame(0, SeparacaoVenda::count());

        // O controle: hoje passa.
        $this->servico()->registrar($this->bruno, $this->fazenda, $ids, 5000.00, $this->dia(0).' 00:00:00', 'sep-hoje');
        $this->assertSame(1, SeparacaoVenda::count());
    }

    public function test_o_animal_de_outra_separacao_aberta_e_o_de_gta_emitida_sao_recusados_com_a_frase_da_reserva(): void
    {
        $ids = $this->novilhas(2);
        $this->separar([$ids[0]], 3100.00, $this->dia(-9), null, 'sep-primeira');
        $boi = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto'])->id;
        app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$boi], 'Frigorífico Pantanal', 1, 6600.00, $this->dia(-4).' 00:00:00', 'gta-1');

        $this->recusado(
            fn () => $this->servico()->registrar($this->bruno, $this->fazenda, [$ids[0]], 3200.00, $this->dia(-1).' 00:00:00', 'sep-outra'),
            "A novilha nº {$ids[0]} está separada para venda desde ".$this->br($this->dia(-9)).'.',
        );
        $this->recusado(
            fn () => $this->servico()->registrar($this->bruno, $this->fazenda, [$boi], 3200.00, $this->dia(-1).' 00:00:00', 'sep-da-gta'),
            "O boi nº {$boi} está na GTA de ".$this->br($this->dia(-4)).' para Frigorífico Pantanal.',
        );
        // Com os dois reservados no mesmo pedido, a frase é a do animal de menor número.
        $this->recusado(
            fn () => $this->servico()->registrar($this->bruno, $this->fazenda, [$boi, $ids[0]], 3200.00, $this->dia(-1).' 00:00:00', 'sep-dois'),
            "A novilha nº {$ids[0]} está separada para venda desde ".$this->br($this->dia(-9)).'.',
        );
        $this->assertSame(1, SeparacaoVenda::count());
    }

    public function test_concluir_com_o_dia_quem_saiu_e_o_valor_final_cria_a_venda_corrigivel_e_anulavel(): void
    {
        $ids = $this->novilhas(15);
        $separacao = $this->separar($ids);
        $quemFicou = $ids[3];
        $saem = array_values(array_diff($ids, [$quemFicou]));

        $resultado = $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-3), $saem, 38500.50, 'clique-1');

        $this->assertFalse($resultado['reenvio_detectado']);
        $s = $separacao->fresh();
        $this->assertSame('concluida', $s->status);
        $this->assertSame('38500.50', (string) $s->valor_final);
        $this->assertSame('41250.00', (string) $s->valor_total, 'o combinado fica como estava');
        $venda = Venda::findOrFail($s->venda_id);
        $this->assertSame('38500.50', (string) $venda->valor_bruto);
        $this->assertCount(14, $venda->animal_ids);
        $this->assertSame($this->dia(-3), $this->diaDe($venda->data_venda));
        $this->assertSame('sep-1:venda', $venda->chave_idempotencia);

        foreach ($saem as $id) {
            $a = Animal::findOrFail($id);
            $this->assertSame('vendido', $a->status);
            $this->assertSame($this->dia(-3), $this->diaDe($a->data_saida));
        }
        $quem = Animal::findOrFail($quemFicou);
        $this->assertSame('ativo', $quem->status, 'quem ficou volta a ser livre');
        $this->assertNull($quem->data_saida);

        $evento = $this->eventos('separacao_venda_concluida')->first();
        $this->assertSame($this->bruno, (int) $evento->usuario_id);
        $this->assertSame('clique-1', $evento->payload['chave_do_pedido']);
        $this->assertSame([$quemFicou], $evento->payload['ficaram']);

        // A venda é igual às de Vendas: corrige o valor e depois anula (R$ 37.900,25, outro valor).
        $corrigida = app(VendaService::class)->corrigir($this->bruno, $venda->id, $saem, 37900.25, 'corrige-sep')['venda'];
        $this->assertSame('37900.25', (string) $corrigida->valor_bruto);
        $anulacao = app(VendaService::class)->anular($this->bruno, $corrigida->id, 'anula-sep')['venda'];
        $this->assertTrue((bool) $anulacao->anulacao);
        $this->assertSame(14, Animal::whereIn('id', $saem)->where('status', 'ativo')->count());

        // SV5 = A: a separação continua concluída; a leitura traz a anulação.
        $this->assertSame('concluida', $separacao->fresh()->status);
        $lido = $this->auth()->getJson("/api/separacoes-venda/{$separacao->id}")->assertOk()->json('separacao');
        $this->assertSame('concluida', $lido['status']);
        $this->assertSame($this->hoje(), $lido['venda_anulada']['em']);
        $this->assertSame('Bruno Costa', $lido['venda_anulada']['por']);
    }

    public function test_concluir_sem_nada_dito_mantem_o_comportamento_de_antes(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 8700.00);

        $this->servico()->concluir($this->bruno, $separacao->id);

        $venda = Venda::findOrFail($separacao->fresh()->venda_id);
        $this->assertSame('8700.00', (string) $venda->valor_bruto);
        $this->assertSame($ids, $venda->animal_ids);
        $this->assertSame($this->hoje(), $this->diaDe($venda->data_venda));
    }

    public function test_concluir_recusa_o_dia_fora_dos_limites_e_o_que_falta_sem_efeito(): void
    {
        $ids = $this->novilhas(4);
        $separacao = $this->separar($ids, 12000.00, $this->dia(-9));
        $deFora = $this->animal()->id;
        $antes = $this->retrato();

        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(1), $ids, 11000.00, 'c1'), 'A data não pode ser depois de hoje.');
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-10), $ids, 11000.00, 'c2'), 'A data não pode ser antes da separação ('.$this->br($this->dia(-9)).').');
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), [], 11000.00, 'c3'), 'Marque ao menos um animal que saiu.');
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), $ids, 0, 'c4'), 'O valor final tem de ser maior que zero.');
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), [$ids[0], $deFora], 11000.00, 'c5'), 'Um ou mais animais não fazem parte desta separação.');
        $this->assertSame('aberta', $separacao->fresh()->status);
        $this->assertSame($antes, $this->retrato());

        // O controle: o dia da própria separação passa.
        $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-9), $ids, 11000.00, 'c6');
        $this->assertSame('concluida', $separacao->fresh()->status);
    }

    public function test_o_animal_que_morreu_nao_sai_na_conclusao_mas_a_morte_entra_e_o_resto_conclui(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 9000.00);
        app(MorteService::class)->registrar($this->bruno, $this->fazenda, [$ids[1]], 'raio', $this->dia(-5).' 09:00:00', 'morte-1');

        // SV2 = A: a morte entrou, e a separação continua aberta com a linha "morreu".
        $this->assertSame('aberta', $separacao->fresh()->status);
        $lido = $this->auth()->getJson("/api/separacoes-venda/{$separacao->id}")->assertOk()->json('separacao');
        $morta = collect($lido['animais'])->firstWhere('id', $ids[1]);
        $this->assertSame('morreu', $morta['saiu']['motivo']);
        $this->assertSame($this->dia(-5), $morta['saiu']['dia']);

        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), $ids, 8500.00, 'c-todos'));
        $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), [$ids[0], $ids[2]], 6100.00, 'c-sem-a-morta');
        $this->assertCount(2, Venda::findOrFail($separacao->fresh()->venda_id)->animal_ids);
    }

    public function test_o_reenvio_do_concluir_com_a_mesma_chave_nao_grava_nada_e_a_chave_de_outra_venda_e_recusada(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 9000.00);

        $primeira = $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), $ids, 8800.00, 'clique-x');
        $reenvio = $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), $ids, 8800.00, 'clique-x');

        $this->assertFalse($primeira['reenvio_detectado']);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame(1, Venda::count());
        $this->assertCount(1, $this->eventos('separacao_venda_concluida'));

        // AU2: a venda achada pela chave da separação é de outra operação (outros animais): a conclusão é recusada sem efeito.
        $outras = $this->novilhas(2, 3100);
        $segunda = $this->separar($outras, 5000.00, $this->dia(-8), null, 'sep-2');
        app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$this->animal()->id], 777.00, $this->hoje().' 08:00:00', 'sep-2:venda');
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $segunda->id, $this->dia(-1), $outras, 4900.00, 'clique-y'), 'A chave de reenvio já pertence a outra venda: nenhum efeito aplicado.');
        $this->assertSame('aberta', $segunda->fresh()->status);
        $this->assertSame(2, Animal::whereIn('id', $outras)->where('status', 'ativo')->count());
    }

    public function test_cancelar_leva_o_motivo_solta_os_animais_e_o_reenvio_nao_grava_de_novo(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 9000.00);

        $this->recusado(fn () => $this->servico()->cancelar($this->bruno, $separacao->id, '   ', 'canc-0'), 'Escreva o motivo do cancelamento.');
        $this->recusado(fn () => $this->servico()->cancelar($this->bruno, $separacao->id, str_repeat('x', 121), 'canc-0'), 'O motivo pode ter no máximo 120 letras.');
        $this->assertSame('aberta', $separacao->fresh()->status);

        $r = $this->servico()->cancelar($this->bruno, $separacao->id, 'O comprador desistiu', 'canc-1');
        $this->assertFalse($r['reenvio_detectado']);
        $s = $separacao->fresh();
        $this->assertSame('cancelada', $s->status);
        $this->assertSame('O comprador desistiu', $s->motivo_cancelamento);
        $this->assertNotNull($s->cancelada_em);
        $evento = $this->eventos('separacao_venda_cancelada')->first();
        $this->assertSame('canc-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->bruno, (int) $evento->usuario_id);

        $this->assertTrue($this->servico()->cancelar($this->bruno, $separacao->id, 'O comprador desistiu', 'canc-1')['reenvio_detectado']);
        $this->recusado(fn () => $this->servico()->cancelar($this->bruno, $separacao->id, 'Outro motivo', 'canc-2'), 'Esta separação já foi cancelada em '.$this->br($this->hoje()).'.');
        $this->assertCount(1, $this->eventos('separacao_venda_cancelada'));

        // Os animais ficaram livres: entram em outra separação.
        $this->separar($ids, 9100.00, $this->dia(-1), null, 'sep-nova');
        // E a cancelada não conclui.
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-1), $ids, 8000.00, 'c-cancelada'));
    }

    public function test_a_leitura_traz_quem_separou_e_quem_emitiu_a_gta(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 9000.00);
        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, [$this->animal(['sexo' => 'macho', 'categoria' => 'adulto'])->id], 'Frigorífico Pantanal', 1, 4100.00, $this->dia(-1).' 00:00:00', 'gta-quem');

        $lista = $this->auth()->getJson("/api/separacoes-venda?fazenda_id={$this->fazenda}")->assertOk()->json('separacoes');
        $this->assertSame('Bruno Costa', $lista[0]['separada_por']);
        $this->assertSame('Bruno Costa', $this->auth()->getJson("/api/separacoes-venda/{$separacao->id}")->assertOk()->json('separacao.separada_por'));
        $this->assertSame('Bruno Costa', $this->auth()->getJson("/api/gtas/{$gta['gta']->id}")->assertOk()->json('gta.emitida_por'));
        $this->assertSame('Bruno Costa', $this->auth()->getJson("/api/gtas?fazenda_id={$this->fazenda}")->assertOk()->json('gtas.0.emitida_por'));
    }

    public function test_a_ficha_do_animal_traz_a_reserva_no_mesmo_formato_da_lista(): void
    {
        $ids = $this->novilhas(2);
        $livre = $this->animal()->id;
        $this->separar([$ids[0]], 4400.00, $this->dia(-9), 'João Pereira');

        $lista = collect($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk()->json('animais'))->keyBy('id');
        $ficha = $this->auth()->getJson("/api/animais/{$ids[0]}?fazenda_id={$this->fazenda}")->assertOk()->json('animal.reserva');

        $this->assertSame($lista[$ids[0]]['reserva'], $ficha);
        $this->assertSame(['tipo' => 'separacao', 'id' => SeparacaoVenda::firstOrFail()->id, 'desde' => $this->dia(-9), 'destino' => 'João Pereira'], $ficha);
        $this->assertNull($this->auth()->getJson("/api/animais/{$livre}?fazenda_id={$this->fazenda}")->assertOk()->json('animal.reserva'));
        $this->assertNull($this->auth()->getJson("/api/animais/{$ids[1]}?fazenda_id={$this->fazenda}")->assertOk()->json('animal.reserva'));
    }

    public function test_a_venda_corrigida_duas_vezes_continua_apontando_para_a_separacao_de_origem(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 41250.00, $this->dia(-9), 'João Pereira');
        $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-3), $ids, 38500.50, 'c-origem');
        $raiz = Venda::findOrFail($separacao->fresh()->venda_id);
        $v2 = app(VendaService::class)->corrigir($this->bruno, $raiz->id, $ids, 37900.25, 'corrige-1')['venda'];
        $v3 = app(VendaService::class)->corrigir($this->bruno, $v2->id, $ids, 36800.75, 'corrige-2')['venda'];

        $esperada = ['id' => $separacao->id, 'data_separacao' => $this->dia(-9), 'comprador' => 'João Pereira', 'valor_combinado' => '41250.00'];
        $lista = collect($this->auth()->getJson("/api/vendas?fazenda_id={$this->fazenda}")->assertOk()->json('vendas'))->keyBy('id');
        // A lista traz só a versão atual; o detalhe abre qualquer versão da cadeia.
        $this->assertSame('separacao', $lista[$v3->id]['canal']);
        $this->assertSame($esperada, $lista[$v3->id]['separacao'], 'a lista, na versão atual');
        foreach ([$raiz->id, $v2->id, $v3->id] as $id) {
            $this->assertSame($esperada, $this->auth()->getJson("/api/vendas/{$id}?fazenda_id={$this->fazenda}")->assertOk()->json('venda.origem.separacao'), "o detalhe, venda {$id}");
        }

        // O controle: a venda direta não tem separação de origem.
        $direta = $this->vender($this->animal()->id);
        $this->assertNull($this->auth()->getJson("/api/vendas/{$direta}?fazenda_id={$this->fazenda}")->assertOk()->json('venda.origem.separacao'));
    }

    public function test_o_canal_da_venda_traz_o_comprador_da_separacao(): void
    {
        $ids = $this->novilhas(3);
        $separacao = $this->separar($ids, 9000.00, $this->dia(-9), 'João Pereira');
        $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-2), $ids, 8800.00, 'c-canal');

        $vendas = $this->auth()->getJson("/api/vendas?fazenda_id={$this->fazenda}")->assertOk()->json('vendas');
        $this->assertCount(1, $vendas);
        $this->assertSame('separacao', $vendas[0]['canal']);
        $this->assertSame('João Pereira', $vendas[0]['comprador']);
    }

    public function test_pelo_http_separar_listar_abrir_concluir_e_cancelar(): void
    {
        $ids = $this->novilhas(15);

        $criada = $this->auth()->postJson('/api/separacoes-venda', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $ids, 'valor_total' => 41250.00, 'data' => $this->dia(-9),
            'comprador' => 'João Pereira', 'chave_idempotencia' => 'http-sep',
        ])->assertStatus(201)->assertJsonPath('separacao.status', 'aberta')->json('separacao');

        $this->auth()->postJson('/api/separacoes-venda', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $ids, 'valor_total' => 41250.00, 'data' => $this->dia(-9), 'chave_idempotencia' => 'http-sep',
        ])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $lista = $this->auth()->getJson("/api/separacoes-venda?fazenda_id={$this->fazenda}")->assertOk()->json('separacoes');
        $this->assertCount(1, $lista);
        $this->assertSame('15 novilhas', $lista[0]['resumo']);
        $this->assertSame('João Pereira', $lista[0]['comprador']);
        $this->assertCount(15, $lista[0]['animais']);
        $this->assertSame("a novilha nº {$ids[0]}", $lista[0]['animais'][0]['rotulo']);

        // GET /api/animais traz a marca da reserva (e o animal livre, nulo).
        $livre = $this->animal()->id;
        $animais = collect($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk()->json('animais'))->keyBy('id');
        $this->assertSame('separacao', $animais[$ids[0]]['reserva']['tipo']);
        $this->assertSame($criada['id'], $animais[$ids[0]]['reserva']['id']);
        $this->assertSame($this->dia(-9), $animais[$ids[0]]['reserva']['desde']);
        $this->assertSame('João Pereira', $animais[$ids[0]]['reserva']['destino']);
        $this->assertNull($animais[$livre]['reserva']);

        $this->auth()->postJson("/api/separacoes-venda/{$criada['id']}/concluir", [
            'data' => $this->dia(-3), 'animal_ids' => array_slice($ids, 0, 14), 'valor_final' => 38500.50, 'chave_idempotencia' => 'http-concluir',
        ])->assertOk()->assertJsonPath('separacao.status', 'concluida')->assertJsonPath('reenvio_detectado', false);
        $lida = $this->auth()->getJson("/api/separacoes-venda/{$criada['id']}")->assertOk()->json('separacao');
        $this->assertSame($this->dia(-3), $lida['concluida_no_dia']);
        $this->assertSame('38500.50', $lida['valor_final']);

        // A recusa da API: sem ninguém marcado.
        $outras = $this->novilhas(2, 3500);
        $segunda = $this->auth()->postJson('/api/separacoes-venda', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => $outras, 'valor_total' => 7000.00, 'data' => $this->dia(-2), 'chave_idempotencia' => 'http-sep-2',
        ])->json('separacao');
        $this->auth()->postJson("/api/separacoes-venda/{$segunda['id']}/concluir", ['data' => $this->dia(-1), 'animal_ids' => [], 'valor_final' => 7000.00, 'chave_idempotencia' => 'x'])
            ->assertStatus(422);
        $this->auth()->postJson("/api/separacoes-venda/{$segunda['id']}/cancelar", ['motivo' => 'O comprador desistiu', 'chave_idempotencia' => 'http-canc'])
            ->assertStatus(201)->assertJsonPath('separacao.status', 'cancelada');
        $cancelada = $this->auth()->getJson("/api/separacoes-venda/{$segunda['id']}")->assertOk()->json('separacao.cancelada');
        $this->assertSame(['em' => $this->hoje(), 'por' => 'Bruno Costa', 'motivo' => 'O comprador desistiu'], $cancelada);
    }

    public function test_a_gta_da_separacao_e_a_separacao_nao_se_misturam_na_conclusao(): void
    {
        $ids = $this->novilhas(2);
        $separacao = $this->separar($ids, 5000.00);
        $gta = app(GtaService::class)->registrar($this->bruno, $this->fazenda, $ids, 'Frigorífico Pantanal', 2, 5200.00, $this->dia(-1).' 00:00:00', 'gta-da-sep', $separacao->id)['gta'];

        // Fecha como `virou_gta` e não conclui mais como separação.
        $this->assertSame('virou_gta', $separacao->fresh()->status);
        $this->assertSame($gta->id, $separacao->fresh()->gta_id);
        $this->recusado(fn () => $this->servico()->concluir($this->bruno, $separacao->id, $this->dia(-1), $ids, 5000.00, 'c-virou'));
        $this->assertInstanceOf(Gta::class, $gta);
        $this->assertSame(0, DB::table('vendas')->count());
    }

    private function vender(int $animal): int
    {
        return app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$animal], 3300.00, $this->hoje().' 08:00:00', 'venda-direta-origem')['venda']->id;
    }
}
