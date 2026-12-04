<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J2b (DA14): desfazer, do banco vazio e pelas rotas, com o mesmo ajudante da J2a. Arquivar o
 * fornecedor que tem compra e reativar; excluir o que não tem nada; tirar do lote; corrigir uma
 * venda que devolve um animal de lote ativo (volta ao lote, o custo não muda); desfazer o lote
 * (todos sem lote, o histórico guarda); corrigir outra venda depois do desfazer (volta sem lote).
 *
 * O elenco: Helena Prado (produtora), "Fazenda Santa Aurora" (GO); fornecedores "Pecuária
 * Horizonte" (com compra) e "Insumos do Vale" (sem nada). Seis animais com custos todos
 * diferentes: 1.850,00 · 3.420,00 · 2.710,00 · 990,00 · 2.265,00 · 4.130,00.
 *
 * O desfazer dos acertos (DAc10), passo -> o que a asserção prova:
 *
 * | Achado | Passo | O que prova |
 * |---|---|---|
 * | B6 | 2b.7a | vermífugo: 10 a R$ 42,00 e 10 a R$ 45,00, 4 usados (saldo 16); desfazer a segunda: saldo 6, preço de volta a 42,00, +1 desfeita, +1 obrigação, +1 forma, eventos `forma_pagamento_liquidada` e `compra_insumo_desfeita`; compra original igual; reenvio sem efeito; desfazer a primeira (6 < 10) e a segunda com outra chave recusados sem rastro |
 * | B10 | 2b.7b | boi marcado rufião, usado num cio, marca tirada (`funcao_reprodutiva_tirada`); cio novo recusado; cio antigo fica na ficha da vaca; garrote rufião trocado para touro com as duas marcas na trilha |
 * | P10 (a) | 2b.7c | prenhez de vaca sem cio nem inseminação: parto previsto e `base_parto` nulos |
 * | B6, B13 | 2b.8 | Carteira com as saídas de R$ 420,00 e R$ 450,00 e a volta de R$ 450,00 (saldo -9.685,00); pagos e recebidos só com as versões atuais, a compra desfeita e a volta; recebido - pago = saldo |
 */
class J2bDesfazerTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const CUSTOS = ['1850.00', '3420.00', '2710.00', '990.00', '2265.00', '4130.00'];

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /** @return list<string> */
    private function custosDe(array $ids): array
    {
        return DB::table('animais')->whereIn('id', $ids)->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->all();
    }

    public function test_j2b_arquivar_tirar_corrigir_e_desfazer_o_lote_do_banco_vazio(): void
    {
        // ---- 2b.0 o elenco, do banco vazio, só pelos caminhos de uso -------------------------
        $this->assertSame(0, DB::table('usuarios')->count());
        $this->elencoDoProdutor('Helena Prado', 'helena@santaaurora.test', 'Fazenda Santa Aurora', 'GO', '39053344705');

        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Pecuária Horizonte', 'chave_idempotencia' => 'f-horizonte'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '2b.0 fornecedor com compra');
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Insumos do Vale', 'chave_idempotencia' => 'f-vale'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '2b.0 fornecedor sem nada');
        $horizonte = DB::table('fornecedores')->where('nome', 'Pecuária Horizonte')->value('id');
        $vale = DB::table('fornecedores')->where('nome', 'Insumos do Vale')->value('id');

        // Seis animais, um grupo para cada custo (valores todos diferentes).
        $grupos = array_map(fn (string $c) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $c], self::CUSTOS);
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $horizonte, 'data_compra' => '2026-04-05 10:00:00', 'chave_idempotencia' => 'compra-1', 'grupos' => $grupos,
        ])->assertCreated()->assertJsonPath('compra.valor_total', '15365.00'))
            ->exatamente([
                'animais' => 6, 'compra_itens' => 6, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1,
            ], ['forma_pagamento_liquidada', 'compra_concluida'], '2b.0 compra dos seis');
        $a = DB::table('animais')->orderBy('id')->pluck('id')->all();
        $this->assertCount(6, $a);
        $this->assertSame(self::CUSTOS, $this->custosDe($a));

        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Recria', 'animal_ids' => $a, 'chave_idempotencia' => 'lote-criar'])
            ->assertCreated()->assertJsonPath('lote.qtd_animais', 6)->assertJsonPath('lote.custo_total', '15365.00'))
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], '2b.0 criar o lote');
        $lote = DB::table('lotes')->value('id');

        // ---- 2b.1 arquivar o fornecedor que tem compra: sai da lista, a compra guarda o nome ---
        Efeitos::de(fn () => $this->acao("/api/fornecedores/{$horizonte}/arquivar", ['chave_idempotencia' => 'arq-1'])->assertOk())
            ->exatamente([], ['fornecedor_arquivado'], '2b.1 arquivar com compra');
        $this->assertSame(['Insumos do Vale'], array_column($this->ler('/api/fornecedores')->json('fornecedores'), 'nome'));
        $this->assertSame(['Insumos do Vale', 'Pecuária Horizonte'], array_column($this->ler('/api/fornecedores', ['incluir_arquivados' => 1])->json('fornecedores'), 'nome'));
        $this->assertSame('Pecuária Horizonte', $this->ler('/api/compras')->assertOk()->json('compras.0.fornecedor.nome'), 'a compra continua com o nome');
        // Fornecedor arquivado não serve para compra nova: recusado, sem rastro.
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $horizonte, 'data_compra' => '2026-04-06 10:00:00', 'chave_idempotencia' => 'compra-arquivado',
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '1000.00']],
        ])->assertStatus(422))->nadaNovo('2b.1 compra com fornecedor arquivado');
        // Excluir o que tem compra: recusado, sem rastro.
        Efeitos::de(fn () => $this->acao("/api/fornecedores/{$horizonte}/excluir", ['chave_idempotencia' => 'exc-recusada'])->assertStatus(422))
            ->nadaNovo('2b.1 excluir com compra');
        // Reenvio do arquivar: nada novo.
        Efeitos::de(fn () => $this->acao("/api/fornecedores/{$horizonte}/arquivar", ['chave_idempotencia' => 'arq-1'])->assertOk())->nadaNovo('2b.1 reenvio do arquivar');
        Efeitos::de(fn () => $this->acao("/api/fornecedores/{$horizonte}/reativar", ['chave_idempotencia' => 'reat-1'])->assertOk())
            ->exatamente([], ['fornecedor_reativado'], '2b.1 reativar');
        $this->assertSame(['Insumos do Vale', 'Pecuária Horizonte'], array_column($this->ler('/api/fornecedores')->json('fornecedores'), 'nome'));
        $this->assertSame(1, DB::table('compras')->where('fornecedor_id', $horizonte)->count(), 'a compra continua ligada ao mesmo fornecedor');

        // ---- 2b.2 excluir o fornecedor sem nada: some de verdade, com o evento ----------------
        Efeitos::de(fn () => $this->acao("/api/fornecedores/{$vale}/excluir", ['chave_idempotencia' => 'exc-vale'])->assertOk())
            ->exatamente(['fornecedores' => -1], ['fornecedor_excluido'], '2b.2 excluir sem nada');
        $this->assertSame(['Pecuária Horizonte'], array_column($this->ler('/api/fornecedores', ['incluir_arquivados' => 1])->json('fornecedores'), 'nome'));

        // ---- 2b.3 tirar do lote o animal de R$ 4.130,00: o custo dele não muda ----------------
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/tirar", ['animal_ids' => [$a[5]], 'chave_idempotencia' => 'lote-tirar'])
            ->assertOk()->assertJsonPath('lote.qtd_animais', 5)->assertJsonPath('lote.custo_total', '11235.00'))
            ->exatamente(['lote_historico' => 1], ['lote_animais_retirados'], '2b.3 tirar do lote');
        $this->assertNull(DB::table('animais')->where('id', $a[5])->value('lote_id'));
        $this->assertSame(self::CUSTOS, $this->custosDe($a));

        // ---- 2b.4 duas vendas de animais do lote; cada uma com o CPV dos animais dela ----------
        // Venda 1: R$ 1.850,00 + R$ 3.420,00 = CPV 5.270,00. Venda 2: R$ 2.710,00 + R$ 990,00 = CPV 3.700,00.
        $vendaAvista = ['forma_pagamento_liquidada', 'venda_concluida'];
        $linhasVenda = fn (int $animais) => ['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => $animais, 'vendas' => 1];
        Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => [$a[0], $a[1]], 'valor_bruto' => 7000.00, 'data_venda' => '2026-06-02 10:00:00', 'chave_idempotencia' => 'venda-1'])->assertCreated())
            ->exatamente($linhasVenda(2), $vendaAvista, '2b.4 venda 1');
        Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => [$a[2], $a[3]], 'valor_bruto' => 4600.00, 'data_venda' => '2026-06-05 10:00:00', 'chave_idempotencia' => 'venda-2'])->assertCreated())
            ->exatamente($linhasVenda(2), $vendaAvista, '2b.4 venda 2');
        $venda1 = DB::table('vendas')->where('chave_idempotencia', 'venda-1')->first();
        $venda2 = DB::table('vendas')->where('chave_idempotencia', 'venda-2')->first();
        $this->assertSame('5270.00', $this->d($venda1->cpv));
        $this->assertSame('3700.00', $this->d($venda2->cpv));
        // O worker roda antes das correções (de minuto em minuto): a Carteira recebe a compra e as duas vendas.
        Efeitos::de(fn () => $this->processarEventos())
            ->exatamente(['contas' => 1, 'lancamentos' => 3], [], '2b.4 o worker leva a compra e as vendas');
        $this->assertSame(['15365.00', '7000.00', '4600.00'], DB::table('lancamentos')->orderBy('id')->pluck('valor')->map(fn ($v) => $this->d($v))->all());
        // O lote mantém só o que está ativo nele: o animal de R$ 2.265,00.
        $this->ler("/api/lotes/{$lote}")->assertJsonPath('lote.qtd_animais', 1)->assertJsonPath('lote.custo_total', '2265.00');

        // ---- 2b.5 corrigir a venda 1 para só o animal de R$ 1.850,00: o outro volta ao lote ativo
        Efeitos::de(fn () => $this->acao("/api/vendas/{$venda1->id}/corrigir", [
            'novos_animal_ids' => [$a[0]], 'novo_valor_bruto' => 3600.00, 'chave_idempotencia' => 'corrige-1',
        ], )->assertOk())
            ->exatamente([
                'formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1,
            ], ['forma_pagamento_liquidada', 'venda_corrigida'], '2b.5 corrigir a venda 1');
        $this->assertSame('ativo', DB::table('animais')->where('id', $a[1])->value('status'));
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $a[1])->value('lote_id'), 'volta ao lote ativo');
        $this->assertNull(DB::table('animais')->where('id', $a[1])->value('data_saida'));
        $this->assertSame(self::CUSTOS, $this->custosDe($a), 'a correção não mexe em custo nenhum');
        $correcao1 = DB::table('vendas')->where('venda_original_id', $venda1->id)->first();
        $this->assertSame('1850.00', $this->d($correcao1->cpv));
        $this->assertSame('3600.00', $this->d($correcao1->valor_bruto));
        // O lote agora tem o animal de R$ 3.420,00 de volta e o de R$ 2.265,00.
        $this->ler("/api/lotes/{$lote}")->assertJsonPath('lote.qtd_animais', 2)->assertJsonPath('lote.custo_total', '5685.00')->assertJsonPath('lote.custo_medio', '2842.50');
        // Reenvio da correção: nada novo.
        Efeitos::de(fn () => $this->acao("/api/vendas/{$venda1->id}/corrigir", [
            'novos_animal_ids' => [$a[0]], 'novo_valor_bruto' => 3600.00, 'chave_idempotencia' => 'corrige-1',
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('2b.5 reenvio da correção');

        // ---- 2b.6 desfazer o lote: todos sem lote, o histórico guarda quem estava -------------
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/desfazer", ['chave_idempotencia' => 'lote-desfazer'])->assertOk())
            ->exatamente(['lote_historico' => 1], ['lote_desfeito'], '2b.6 desfazer o lote');
        $this->assertSame(0, DB::table('animais')->whereNotNull('lote_id')->count(), 'todos sem lote, até os vendidos');
        $this->assertNotNull(DB::table('lotes')->where('id', $lote)->value('desfeito_em'));
        $this->assertSame(self::CUSTOS, $this->custosDe($a), 'desfazer o lote não mexe em custo nenhum');
        $historico = DB::table('lote_historico')->where('lote_id', $lote)->orderBy('id')->get();
        $this->assertSame(['criado', 'retirados', 'desfeito'], $historico->pluck('tipo')->all(), 'o histórico guarda');
        $this->assertSame([$a[0], $a[1], $a[2], $a[3], $a[4]], json_decode($historico[2]->animal_ids, true), 'quem estava no lote ao desfazer');
        // Lote desfeito recusa colocar e tirar, sem rastro.
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/colocar", ['animal_ids' => [$a[5]], 'chave_idempotencia' => 'colocar-recusado'])->assertStatus(422))
            ->nadaNovo('2b.6 colocar em lote desfeito');
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/desfazer", ['chave_idempotencia' => 'lote-desfazer'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('2b.6 reenvio do desfazer');

        // ---- 2b.7 corrigir a venda 2 depois do desfazer: o animal volta ativo e sem lote -------
        Efeitos::de(fn () => $this->acao("/api/vendas/{$venda2->id}/corrigir", [
            'novos_animal_ids' => [$a[2]], 'novo_valor_bruto' => 2500.00, 'chave_idempotencia' => 'corrige-2',
        ])->assertOk())
            ->exatamente([
                'formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1,
            ], ['forma_pagamento_liquidada', 'venda_corrigida'], '2b.7 corrigir a venda 2 depois do desfazer');
        $this->assertSame('ativo', DB::table('animais')->where('id', $a[3])->value('status'));
        $this->assertNull(DB::table('animais')->where('id', $a[3])->value('lote_id'), 'volta sem lote');
        $this->assertSame(self::CUSTOS, $this->custosDe($a));
        $correcao2 = DB::table('vendas')->where('venda_original_id', $venda2->id)->first();
        $this->assertSame('2710.00', $this->d($correcao2->cpv));
        // O lote desfeito não ganha o animal de volta nem fica com histórico novo.
        $this->assertSame(3, DB::table('lote_historico')->where('lote_id', $lote)->count());

        // ---- 2b.7a desfazer a compra de insumo: um vermífugo comprado duas vezes por engano ------
        $compraInsumo = fn (string $data, string $chave, array $item) => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $horizonte, 'data_compra' => $data, 'chave_idempotencia' => $chave, 'itens' => [$item],
        ]);
        $linhasCompraInsumo = fn (int $insumos) => array_filter(['compra_insumo_itens' => 1, 'compras_insumo' => 1, 'formas_pagamento' => 1, 'insumos' => $insumos, 'obrigacoes_financeiras' => 1]);
        $eventosCompraInsumo = ['forma_pagamento_liquidada', 'compra_insumo_concluida'];
        Efeitos::de(fn () => $compraInsumo('2026-06-10 09:00:00', 'verm-1', ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 10, 'valor_unitario' => 42])->assertCreated())
            ->exatamente($linhasCompraInsumo(1), $eventosCompraInsumo, '2b.7a primeira compra do vermífugo');
        $vermifugo = (int) DB::table('insumos')->where('nome', 'Vermífugo Ivermax')->value('id');
        Efeitos::de(fn () => $compraInsumo('2026-06-11 09:00:00', 'verm-2', ['insumo_id' => $vermifugo, 'quantidade' => 10, 'valor_unitario' => 45])->assertCreated())
            ->exatamente($linhasCompraInsumo(0), $eventosCompraInsumo, '2b.7a segunda compra do vermífugo');
        $compra1 = (int) DB::table('compras_insumo')->orderBy('id')->value('id');
        $compra2 = (int) DB::table('compras_insumo')->orderByDesc('id')->value('id');
        $this->assertEquals(45, DB::table('insumos')->where('id', $vermifugo)->value('valor_referencia'));
        // 4 frascos usados num evento de saúde: o saldo é 16.
        Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$a[1], $a[3], $a[4], $a[5]], 'insumo_id' => $vermifugo, 'quantidade' => 4,
            'descricao' => 'Vermifugação do lote Recria', 'data_aplicacao' => '2026-06-12 08:00:00', 'chave_idempotencia' => 'verm-uso',
        ])->assertCreated())
            ->exatamente(['consumos_insumo' => 1, 'eventos_saude' => 1], ['consumo_insumo_registrado', 'evento_saude_registrado'], '2b.7a usar o vermífugo');
        $estoque = $this->ler("/api/insumos/{$vermifugo}")->assertOk()->json();
        $this->assertSame(['uso', 'compra', 'compra'], array_column($estoque['movimentos'], 'tipo'));
        $this->assertSame('16.00', $estoque['soma_dos_movimentos']);
        $compraAntes = (array) DB::table('compras_insumo')->where('id', $compra2)->first();

        // Desfazer a segunda compra: sai 10 do estoque (saldo 6), o preço volta a 42,00 e o valor volta em dinheiro.
        Efeitos::de(fn () => $this->acao("/api/compras-insumo/{$compra2}/desfazer", ['chave_idempotencia' => 'verm-desfaz'])->assertCreated()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['compras_insumo_desfeitas' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_insumo_desfeita'], '2b.7a desfazer a segunda compra');
        $this->assertEquals(6, DB::table('insumos')->where('id', $vermifugo)->value('quantidade'));
        $this->assertEquals(42, DB::table('insumos')->where('id', $vermifugo)->value('valor_referencia'));
        $this->assertSame($compraAntes, (array) DB::table('compras_insumo')->where('id', $compra2)->first(), 'a compra original não muda');
        $this->assertEquals(450, DB::table('obrigacoes_financeiras')->where('compra_insumo_desfeita_id', DB::table('compras_insumo_desfeitas')->value('id'))->value('valor'));
        $estoque = $this->ler("/api/insumos/{$vermifugo}")->assertOk()->json();
        $this->assertSame(['compra_desfeita', 'uso', 'compra', 'compra'], array_column($estoque['movimentos'], 'tipo'));
        $this->assertSame('6.00', $estoque['soma_dos_movimentos']);
        // O mesmo pedido de novo: reenvio, nada novo.
        Efeitos::de(fn () => $this->acao("/api/compras-insumo/{$compra2}/desfazer", ['chave_idempotencia' => 'verm-desfaz'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('2b.7a reenvio do desfazer');
        // Recusas sem rastro: a primeira (6 no estoque, a compra trouxe 10) e a segunda com outra chave (já foi desfeita).
        Efeitos::de(fn () => $this->acao("/api/compras-insumo/{$compra1}/desfazer", ['chave_idempotencia' => 'verm-desfaz-1'])->assertStatus(422))
            ->nadaNovo('2b.7a desfazer a primeira sem estoque');
        Efeitos::de(fn () => $this->acao("/api/compras-insumo/{$compra2}/desfazer", ['chave_idempotencia' => 'verm-desfaz-outra'])->assertStatus(422))
            ->nadaNovo('2b.7a desfazer de novo com outra chave');

        // ---- 2b.7b tirar a marca: um boi do rebanho existente (R$ 5.150,00) e uma vaca (R$ 3.980,00) -------
        Efeitos::de(fn () => $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-15', 'chave_idempotencia' => 'rebanho-existente',
            'grupos' => [
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '5150.00'],
                ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'valor_por_cabeca' => '3980.00'],
            ],
        ])->assertCreated())
            ->exatamente(['animais' => 3, 'entrada_patrimonio_inicial_animais' => 3, 'entradas_patrimonio_inicial' => 1], ['patrimonio_inicial_registrado'], '2b.7b o rebanho existente');
        $boi = (int) DB::table('animais')->where('custo_aquisicao', '5150.00')->value('id');
        [$vaca, $vacaSemCobertura] = DB::table('animais')->where('custo_aquisicao', '3980.00')->orderBy('id')->pluck('id')->all();
        Efeitos::de(fn () => $this->acao("/api/animais/{$boi}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'marca-boi'])->assertOk())
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_marcada'], '2b.7b marcar o boi rufião');
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $vaca, 'rufiao_id' => $boi, 'data_marcacao' => '2026-06-20 06:00:00', 'chave_idempotencia' => 'cio-boi',
        ])->assertCreated())->exatamente(['marcacoes_cio' => 1], ['marcacao_cio_registrada'], '2b.7b o cio com o boi marcado');
        Efeitos::de(fn () => $this->acao("/api/animais/{$boi}/funcao-reprodutiva", ['funcao' => null, 'chave_idempotencia' => 'tira-boi'])->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_tirada'], '2b.7b tirar a marca do boi');
        $this->assertNull(DB::table('animais')->where('id', $boi)->value('funcao_reprodutiva'));
        Efeitos::de(fn () => $this->acao("/api/animais/{$boi}/funcao-reprodutiva", ['funcao' => null, 'chave_idempotencia' => 'tira-boi'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('2b.7b reenvio de tirar a marca');
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $vaca, 'rufiao_id' => $boi, 'data_marcacao' => '2026-06-25 06:00:00', 'chave_idempotencia' => 'cio-boi-sem-marca',
        ])->assertStatus(422))->nadaNovo('2b.7b cio novo com o boi sem a marca');
        // O cio antigo continua na ficha da vaca, com o boi; a ficha do boi guarda a marca e a retirada.
        $fichaVaca = $this->ler("/api/animais/{$vaca}")->assertOk()->json();
        $this->assertSame(['cio'], array_column($fichaVaca['historico'], 'tipo'));
        $this->assertSame($boi, $fichaVaca['historico'][0]['quem_montou']['id']);
        $fichaBoi = $this->ler("/api/animais/{$boi}")->assertOk()->json();
        $this->assertNull($fichaBoi['animal']['funcao_reprodutiva']);
        $this->assertSame(['cadastro', 'cadastro', 'montou'], array_column($fichaBoi['historico'], 'tipo'));
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $fichaBoi['historico'][0]['antes']);
        $this->assertSame(['funcao_reprodutiva' => null], $fichaBoi['historico'][0]['depois']);
        // Um garrote marcado futuro rufião e trocado para futuro touro: a trilha guarda as duas marcas.
        Efeitos::de(fn () => $this->acao("/api/animais/{$a[4]}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'garrote-rufiao'])->assertOk())
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_marcada'], '2b.7b garrote futuro rufião');
        Efeitos::de(fn () => $this->acao("/api/animais/{$a[4]}/funcao-reprodutiva", ['funcao' => 'touro', 'chave_idempotencia' => 'garrote-touro'])->assertOk())
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_marcada'], '2b.7b garrote trocado para futuro touro');
        $trilha = array_values(array_filter($this->ler("/api/animais/{$a[4]}")->json('historico'), fn ($i) => $i['tipo'] === 'cadastro'));
        $this->assertSame([['funcao_reprodutiva' => 'touro'], ['funcao_reprodutiva' => 'rufiao']], array_column($trilha, 'depois'));
        $this->assertSame([['funcao_reprodutiva' => 'rufiao'], ['funcao_reprodutiva' => null]], array_column($trilha, 'antes'));

        // ---- 2b.7c prenhez sem cobertura registrada (P10 a): sem cio nem inseminação, sem parto previsto ----
        Efeitos::de(fn () => $this->acao('/api/confirmacoes-prenhez', [
            'vaca_id' => $vacaSemCobertura, 'resultado' => 'positivo', 'tipo_exame' => 'toque', 'data_confirmacao' => '2026-07-02 09:00:00', 'chave_idempotencia' => 'prenhez-sem-cobertura',
        ])->assertCreated())->exatamente(['confirmacoes_prenhez' => 1], ['confirmacao_prenhez_registrada'], '2b.7c prenhez sem cobertura');
        $semCobertura = DB::table('confirmacoes_prenhez')->where('vaca_id', $vacaSemCobertura)->first();
        $this->assertNull($semCobertura->data_parto_estimada);
        $this->assertNull($semCobertura->base_parto);
        $this->assertNull($semCobertura->data_base_parto);
        $this->assertNull($this->ler("/api/animais/{$vacaSemCobertura}")->json('historico.0.data_parto_estimada'));

        // ---- 2b.8 a Carteira, depois do worker: as correções e as duas compras do vermífugo ------
        Efeitos::de(fn () => $this->processarEventos())
            ->exatamente(['lancamentos' => 5], [], '2b.8 o worker leva as diferenças das correções e o vermífugo');
        $lanc = DB::table('lancamentos')->orderBy('id')->get();
        // Compra 15.365,00 (saída); vendas 7.000,00 e 4.600,00 (entradas); correções: -3.400,00 e -2.100,00;
        // vermífugo: saídas de 420,00 e 450,00 e, de volta, a entrada de 450,00.
        $this->assertSame(['saida', 'entrada', 'entrada', 'saida', 'saida', 'saida', 'saida', 'entrada'], $lanc->pluck('tipo')->all());
        $this->assertSame(['15365.00', '7000.00', '4600.00', '3400.00', '2100.00', '420.00', '450.00', '450.00'], $lanc->pluck('valor')->map(fn ($v) => $this->d($v))->all());
        $saldo = $lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
        $this->assertSame('-9685.00', $this->d($saldo), 'a Carteira vale 3.600,00 + 2.500,00 + 450,00 - 15.365,00 - 420,00 - 450,00');
        // B13: pagos e recebidos só com as versões atuais das vendas corrigidas, a compra desfeita e a volta.
        $pagos = $this->ler('/api/pagos-e-recebidos')->assertOk()->json();
        $porOrigem = collect($pagos['itens'])->groupBy(fn ($i) => $i['direcao'].':'.$i['origem']['tipo']);
        $this->assertSame(['pago:compra' => 1, 'pago:compra_insumo' => 2, 'recebido:compra_insumo_desfeita' => 1, 'recebido:venda' => 2], $porOrigem->map->count()->sortKeys()->all());
        $this->assertSame([true, true], $porOrigem['recebido:venda']->pluck('origem.corrigida')->all());
        $this->assertSame(['2500.00', '3600.00'], $porOrigem['recebido:venda']->pluck('valor')->sort()->values()->all(), 'só as versões atuais');
        $this->assertSame([false, true], $porOrigem['pago:compra_insumo']->sortBy('valor')->pluck('origem.desfeita')->all(), 'a compra de R$ 450,00 está desfeita');
        $this->assertSame('450.00', $porOrigem['recebido:compra_insumo_desfeita'][0]['valor']);
        $this->assertSame('16235.00', $pagos['total_pago'], '15.365,00 + 420,00 + 450,00');
        $this->assertSame('6550.00', $pagos['total_recebido'], '3.600,00 + 2.500,00 + 450,00');
        $this->assertSame($this->d($saldo), $this->d((float) $pagos['total_recebido'] - (float) $pagos['total_pago']), 'igual ao saldo da Carteira');
        $this->assertSame(0, DB::table('eventos_dominio')->where('status_consequencia', '!=', 'concluido')->count());
        Efeitos::de(fn () => $this->processarEventos())->nadaNovo('2b.8 o worker de novo');
    }
}
