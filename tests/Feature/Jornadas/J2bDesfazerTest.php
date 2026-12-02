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

        // ---- 2b.8 a Carteira, depois do worker: só a diferença de cada correção ----------------
        Efeitos::de(fn () => $this->processarEventos())
            ->exatamente(['lancamentos' => 2], [], '2b.8 o worker leva as diferenças das correções');
        $lanc = DB::table('lancamentos')->orderBy('id')->get();
        // Compra 15.365,00 (saída); vendas 7.000,00 e 4.600,00 (entradas); correções: -3.400,00 e -2.100,00.
        $this->assertSame(['saida', 'entrada', 'entrada', 'saida', 'saida'], $lanc->pluck('tipo')->all());
        $this->assertSame(['15365.00', '7000.00', '4600.00', '3400.00', '2100.00'], $lanc->pluck('valor')->map(fn ($v) => $this->d($v))->all());
        $saldo = $lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
        $this->assertSame('-9265.00', $this->d($saldo), 'a Carteira vale 3.600,00 + 2.500,00 - 15.365,00');
        $this->assertSame(0, DB::table('eventos_dominio')->where('status_consequencia', '!=', 'concluido')->count());
        Efeitos::de(fn () => $this->processarEventos())->nadaNovo('2b.8 o worker de novo');
    }
}
