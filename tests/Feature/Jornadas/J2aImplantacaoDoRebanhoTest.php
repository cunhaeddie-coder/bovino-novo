<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J2a (DA14), o "fim da etapa 2": do banco vazio, o produtor cadastra o rebanho que já tinha,
 * registra compras, monta um lote e usa Vendas, GTA, Saúde, Reprodução e Pastagem com os dados
 * da fazenda. Só caminhos de uso: o usuário, a fazenda e o titular nascem como em MontaElenco e
 * tudo o mais é rota HTTP com a sessão do login. Cada passo confere TODAS as tabelas e os
 * eventos exatos (Efeitos); valores diferentes em tudo, para um número trocado não passar.
 *
 * O elenco: Marcos Teixeira (produtor), fazenda "Fazenda Três Barras" (MT); fornecedores
 * "Agropecuária Boa Vista" (animais) e "Casa Veterinária Cerrado" (vacina).
 */
class J2aImplantacaoDoRebanhoTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    /** Os eventos de uma compra/venda: a forma de pagamento (já liquidada) sai antes do fato. */
    private const AVISTA_COMPRA = ['forma_pagamento_liquidada', 'compra_concluida'];

    private const AVISTA_VENDA = ['forma_pagamento_liquidada', 'venda_concluida'];

    public function test_j2a_do_banco_vazio_ate_o_lote_as_vendas_e_a_carteira(): void
    {
        // ---- 2a.0 o banco está vazio ------------------------------------------------------
        foreach (['usuarios', 'fazendas', 'animais', 'fornecedores', 'compras', 'lotes', 'vendas', 'eventos_dominio', 'contas', 'lancamentos'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }

        // ---- 2a.1 o produtor se cadastra, a fazenda nasce e o titular da Carteira é ligado ----
        $this->elencoDoProdutor('Marcos Teixeira', 'marcos@tresbarras.test', 'Fazenda Três Barras', 'MT', '52998224725');
        $this->assertSame(1, DB::table('usuarios')->count());
        $this->assertSame(1, DB::table('fazendas')->count());
        $this->assertSame(1, DB::table('papeis')->where('papel', 'dono')->count());
        $this->assertSame(0, DB::table('eventos_dominio')->count(), 'cadastrar, criar a fazenda e entrar não geram evento');

        // ---- 2a.2 dois fornecedores (E1) ---------------------------------------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', [
            'nome' => 'Agropecuária Boa Vista', 'telefone' => '65 99911-2233', 'documento' => '11222333000181', 'chave_idempotencia' => 'forn-a',
        ])->assertCreated())->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '2a.2 fornecedor A');
        Efeitos::de(fn () => $this->acao('/api/fornecedores', [
            'nome' => 'Casa Veterinária Cerrado', 'chave_idempotencia' => 'forn-b',
        ])->assertCreated())->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '2a.2 fornecedor B');
        $fornA = DB::table('fornecedores')->where('nome', 'Agropecuária Boa Vista')->value('id');
        $fornB = DB::table('fornecedores')->where('nome', 'Casa Veterinária Cerrado')->value('id');
        $lista = $this->ler('/api/fornecedores')->assertOk()->json('fornecedores');
        $this->assertSame(['Agropecuária Boa Vista', 'Casa Veterinária Cerrado'], array_column($lista, 'nome'));

        // ---- 2a.3 o rebanho que a fazenda já tinha (E5): sem dinheiro nenhum ----------------
        Efeitos::de(fn () => $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-01', 'chave_idempotencia' => 'rebanho-1',
            'grupos' => [
                ['quantidade' => 12, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4800.00'],
                ['quantidade' => 5, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'valor_por_cabeca' => '1650.00'],
            ],
        ])->assertCreated()->assertJsonPath('entrada.valor_total_declarado', '65850.00'))
            ->exatamente(['animais' => 17, 'entrada_patrimonio_inicial_animais' => 17, 'entradas_patrimonio_inicial' => 1], ['patrimonio_inicial_registrado'], '2a.3 rebanho existente');
        // 12 x 4.800,00 + 5 x 1.650,00 = 57.600,00 + 8.250,00; o valor declarado é o custo de cada animal.
        $this->assertSame(12, DB::table('animais')->where('custo_aquisicao', '4800.00')->where('sexo', 'femea')->where('tipo_origem', 'patrimonio_inicial')->count());
        $this->assertSame(5, DB::table('animais')->where('custo_aquisicao', '1650.00')->where('sexo', 'a_sexar')->where('categoria', 'bezerro')->count());
        $this->assertSame('65850.00', number_format((float) DB::table('animais')->sum('custo_aquisicao'), 2, '.', ''));
        // Reenvio com a mesma chave: nada novo, nem evento.
        Efeitos::de(fn () => $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-01', 'chave_idempotencia' => 'rebanho-1',
            'grupos' => [['quantidade' => 12, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4800.00']],
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('2a.3 reenvio');

        $vacas = DB::table('animais')->where('sexo', 'femea')->orderBy('id')->pluck('id')->all(); // 1..12
        $bezerros = DB::table('animais')->where('sexo', 'a_sexar')->orderBy('id')->pluck('id')->all(); // 13..17
        $this->assertCount(12, $vacas);
        $this->assertCount(5, $bezerros);
        $pend = $this->ler('/api/animais')->assertOk()->json('pendencias');
        $this->assertSame(['a_sexar' => 5, 'sem_categoria' => 0], $pend);

        // ---- 2a.4 informar o sexo dos bezerros: 3 machos e 2 fêmeas (E5, completar dados) ----
        Efeitos::de(fn () => $this->acao('/api/animais/completar', [
            'chave_idempotencia' => 'sexar-1',
            'alteracoes' => [
                ['animal_id' => $bezerros[0], 'sexo' => 'macho'], ['animal_id' => $bezerros[1], 'sexo' => 'macho'], ['animal_id' => $bezerros[2], 'sexo' => 'macho'],
                ['animal_id' => $bezerros[3], 'sexo' => 'femea'], ['animal_id' => $bezerros[4], 'sexo' => 'femea'],
            ],
        ])->assertOk()->assertJsonPath('quantidade', 5))
            ->exatamente(['animal_cadastro_historico' => 1], ['cadastro_do_animal_completado'], '2a.4 informar o sexo');
        $this->assertSame(3, DB::table('animais')->where('id', '>=', $bezerros[0])->where('id', '<=', $bezerros[4])->where('sexo', 'macho')->count());
        $this->assertSame(14, DB::table('animais')->where('sexo', 'femea')->count());
        $this->assertSame(['a_sexar' => 0, 'sem_categoria' => 0], $this->ler('/api/animais')->json('pendencias'));
        $this->assertSame(0, DB::table('animais')->where('sexo', 'a_sexar')->count());
        // O valor declarado não muda com a informação do sexo.
        $this->assertSame(5, DB::table('animais')->where('custo_aquisicao', '1650.00')->count());

        // ---- 2a.5 compra de 6 garrotes Nelore a R$ 2.350,00, do fornecedor A (E2) ------------
        $dadosGarrotes = [
            'fornecedor_id' => $fornA, 'data_compra' => '2026-04-10 09:00:00', 'chave_idempotencia' => 'compra-garrotes',
            'grupos' => [['quantidade' => 6, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2350.00']],
        ];
        Efeitos::de(fn () => $this->acao('/api/compras', $dadosGarrotes)->assertCreated()->assertJsonPath('compra.valor_total', '14100.00'))
            ->exatamente([
                'animais' => 6, 'compra_itens' => 6, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1,
            ], self::AVISTA_COMPRA, '2a.5 compra dos garrotes');
        $garrotes = DB::table('animais')->where('tipo_origem', 'comprado')->orderBy('id')->pluck('id')->all(); // 18..23
        $this->assertCount(6, $garrotes);
        $this->assertSame(6, DB::table('animais')->whereIn('id', $garrotes)->where('custo_aquisicao', '2350.00')->where('sexo', 'macho')->where('categoria', 'jovem')->whereNull('lote_id')->count());
        Efeitos::de(fn () => $this->acao('/api/compras', $dadosGarrotes)->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('2a.5 reenvio da compra');

        // ---- 2a.6 compra de 2 vacas com cria ao pé (vaca R$ 4.200,00, cria R$ 1.800,00) ------
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornA, 'data_compra' => '2026-04-12 15:30:00', 'chave_idempotencia' => 'compra-vacas',
            'grupos' => [[
                'quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4200.00',
                'cria' => ['sexo' => 'a_sexar', 'raca' => 'Nelore', 'preco_por_cabeca' => '1800.00'],
            ]],
        ])->assertCreated()->assertJsonPath('compra.valor_total', '12000.00'))
            ->exatamente([
                'animais' => 4, 'compra_itens' => 4, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1,
            ], self::AVISTA_COMPRA, '2a.6 compra de vacas com cria');
        $pares = DB::table('animais')->where('id', '>', $garrotes[5])->orderBy('id')->get();
        $this->assertSame(['4200.00', '1800.00', '4200.00', '1800.00'], $pares->pluck('custo_aquisicao')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());
        $this->assertSame([null, $pares[0]->id, null, $pares[2]->id], $pares->pluck('mae_id')->all());
        $this->assertSame(['femea', 'a_sexar', 'femea', 'a_sexar'], $pares->pluck('sexo')->all());
        $this->assertSame(['adulto', 'bezerro', 'adulto', 'bezerro'], $pares->pluck('categoria')->all());
        $this->assertSame(['a_sexar' => 2, 'sem_categoria' => 0], $this->ler('/api/animais')->json('pendencias'));

        // ---- 2a.7 compra de insumo (a vacina), do fornecedor B: 20 doses a R$ 6,40 -------------
        Efeitos::de(fn () => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornB, 'data_compra' => '2026-04-15 10:00:00', 'chave_idempotencia' => 'compra-vacina',
            'itens' => [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'saco'], 'quantidade' => 20, 'valor_unitario' => 6.40]],
        ])->assertCreated())
            ->exatamente([
                'compra_insumo_itens' => 1, 'compras_insumo' => 1, 'formas_pagamento' => 1, 'insumos' => 1, 'obrigacoes_financeiras' => 1,
            ], ['forma_pagamento_liquidada', 'compra_insumo_concluida'], '2a.7 compra de insumo');
        $vacina = $this->ler('/api/insumos')->assertOk()->json('insumos.0');
        $this->assertSame('Vacina contra aftosa', $vacina['nome']);
        $this->assertEquals(20, $vacina['quantidade']);
        $this->assertSame('128.00', number_format((float) DB::table('compras_insumo')->value('valor_total'), 2, '.', ''));
        // Cada compra está ligada ao fornecedor certo: os animais ao A, a vacina ao B.
        $this->assertSame(2, DB::table('compras')->where('fornecedor_id', $fornA)->count());
        $this->assertSame(0, DB::table('compras')->where('fornecedor_id', $fornB)->count());
        $this->assertSame($fornB, (int) DB::table('compras_insumo')->value('fornecedor_id'));

        // ---- 2a.8 o lote "Garrotes" com os 6; tirar 1 (E4) -----------------------------------
        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Garrotes', 'animal_ids' => $garrotes, 'chave_idempotencia' => 'lote-criar'])
            ->assertCreated()->assertJsonPath('lote.qtd_animais', 6)->assertJsonPath('lote.custo_total', '14100.00')->assertJsonPath('lote.custo_medio', '2350.00'))
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], '2a.8 criar o lote');
        $lote = DB::table('lotes')->where('nome', 'Garrotes')->value('id');
        $this->assertSame(6, DB::table('animais')->where('lote_id', $lote)->count());

        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/tirar", ['animal_ids' => [$garrotes[0]], 'chave_idempotencia' => 'lote-tirar'])
            ->assertOk()->assertJsonPath('lote.qtd_animais', 5)->assertJsonPath('lote.custo_total', '11750.00'))
            ->exatamente(['lote_historico' => 1], ['lote_animais_retirados'], '2a.8 tirar um animal do lote');
        $this->assertNull(DB::table('animais')->where('id', $garrotes[0])->value('lote_id'));
        // Formar e mexer no lote não muda o custo de nenhum animal.
        $this->assertSame(6, DB::table('animais')->whereIn('id', $garrotes)->where('custo_aquisicao', '2350.00')->count());

        // ---- 2a.9 levar o lote para um piquete novo (Pastagem) -------------------------------
        Efeitos::de(fn () => $this->acao('/api/trocas-piquete', [
            'lote_id' => $lote, 'piquete_novo' => ['nome' => 'Piquete do Açude', 'dias_descanso' => 35],
            'data_troca' => '2026-04-20', 'chave_idempotencia' => 'troca-1',
        ])->assertCreated())
            ->exatamente(['piquetes' => 1, 'trocas_piquete' => 1], ['troca_piquete_registrada'], '2a.9 lote no piquete novo');
        $this->assertSame('Piquete do Açude', DB::table('piquetes')->value('nome'));
        $this->assertSame($lote, (int) DB::table('trocas_piquete')->value('lote_id'));

        // ---- 2a.10 vacinar 3 vacas (Saúde): 3 doses saem do estoque da vacina -----------------
        Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$vacas[2], $vacas[3], $vacas[4]], 'insumo_id' => $vacina['id'], 'quantidade' => 3,
            'descricao' => 'Vacinação contra aftosa', 'data_aplicacao' => '2026-04-25 08:00:00', 'chave_idempotencia' => 'saude-1',
        ])->assertCreated())
            ->exatamente(['consumos_insumo' => 1, 'eventos_saude' => 1], ['consumo_insumo_registrado', 'evento_saude_registrado'], '2a.10 vacinar três vacas');
        $this->assertEquals(17, DB::table('insumos')->where('id', $vacina['id'])->value('quantidade'));
        $this->assertSame([$vacas[2], $vacas[3], $vacas[4]], json_decode(DB::table('eventos_saude')->value('animal_ids'), true), 'as 3 vacas do rebanho existente');

        // ---- 2a.11 Reprodução: marcar o cio e confirmar a prenhez de uma vaca ------------------
        $rufiao = $bezerros[0]; // um dos 3 machos informados em 2a.4
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $vacas[1], 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-05-02 06:30:00', 'chave_idempotencia' => 'cio-1',
        ])->assertCreated())
            ->exatamente(['marcacoes_cio' => 1], ['marcacao_cio_registrada'], '2a.11 marcar o cio');
        Efeitos::de(fn () => $this->acao('/api/confirmacoes-prenhez', [
            'vaca_id' => $vacas[1], 'resultado' => 'positivo', 'tipo_exame' => 'ultrassom', 'data_confirmacao' => '2026-06-04 09:00:00', 'chave_idempotencia' => 'prenhez-1',
        ])->assertCreated())
            ->exatamente(['confirmacoes_prenhez' => 1], ['confirmacao_prenhez_registrada'], '2a.11 confirmar a prenhez');
        $this->assertSame('2027-03-14', substr(DB::table('confirmacoes_prenhez')->value('data_parto_estimada'), 0, 10), '4/6/2026 + 283 dias');
        // A Reprodução só aceita sexo conhecido: a cria "a sexar" da compra é recusada, sem rastro.
        $criaASexar = $pares[1]->id;
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $criaASexar, 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-05-03 06:30:00', 'chave_idempotencia' => 'cio-recusado',
        ])->assertStatus(422))->nadaNovo('2a.11 a sexar recusada na Reprodução');

        // ---- 2a.12 vender 1 vaca do rebanho existente: o CPV é o valor declarado --------------
        Efeitos::de(fn () => $this->acao('/api/vendas', [
            'animal_ids' => [$vacas[0]], 'valor_bruto' => 5600.00, 'data_venda' => '2026-06-10 11:00:00', 'chave_idempotencia' => 'venda-vaca',
        ])->assertCreated())
            ->exatamente([
                'formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1,
            ], self::AVISTA_VENDA, '2a.12 venda de uma vaca do rebanho existente');
        $vendaVaca = DB::table('vendas')->where('chave_idempotencia', 'venda-vaca')->first();
        $this->assertSame('4800.00', number_format((float) $vendaVaca->cpv, 2, '.', ''), 'CPV = valor declarado');
        $this->assertSame('5600.00', number_format((float) $vendaVaca->valor_bruto, 2, '.', ''));
        $this->assertSame('vendido', DB::table('animais')->where('id', $vacas[0])->value('status'));

        // ---- 2a.13 GTA de 2 garrotes do lote: emitir e concluir (a venda nasce na conclusão) ---
        Efeitos::de(fn () => $this->acao('/api/gtas', [
            'animal_ids' => [$garrotes[1], $garrotes[2]], 'destino' => 'Frigorífico Rio Verde, GO', 'valor_bruto' => 5900.00,
            'data_emissao' => '2026-06-20 08:00:00', 'chave_idempotencia' => 'gta-1',
        ])->assertCreated())->exatamente(['gtas' => 1], [], '2a.13 emitir a GTA');
        $gta = DB::table('gtas')->value('id');
        Efeitos::de(fn () => $this->acao("/api/gtas/{$gta}/concluir", [])->assertOk())
            ->exatamente([
                'formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 2, 'vendas' => 1,
            ], ['forma_pagamento_liquidada', 'venda_concluida', 'gta_concluida'], '2a.13 concluir a GTA');
        $vendaGta = DB::table('vendas')->orderByDesc('id')->first();
        $this->assertSame('4700.00', number_format((float) $vendaGta->cpv, 2, '.', ''), 'CPV de 2 garrotes a R$ 2.350,00');
        $this->assertSame('5900.00', number_format((float) $vendaGta->valor_bruto, 2, '.', ''));
        $this->assertSame(2, DB::table('animais')->whereIn('id', [$garrotes[1], $garrotes[2]])->where('status', 'vendido')->count());

        // ---- 2a.14 o lote no fim: a soma é o custo dos 3 garrotes que ficaram -----------------
        $this->ler("/api/lotes/{$lote}")->assertOk()
            ->assertJsonPath('lote.qtd_animais', 3)->assertJsonPath('lote.custo_total', '7050.00')->assertJsonPath('lote.custo_medio', '2350.00');
        $this->assertSame([$garrotes[3], $garrotes[4], $garrotes[5]], DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->orderBy('id')->pluck('id')->all());
        $this->assertSame('7050.00', number_format((float) DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->sum('custo_aquisicao'), 2, '.', ''));

        // ---- 2a.15 as vendas pela rota de leitura: cada uma com o seu CPV --------------------
        $vendas = collect($this->ler('/api/vendas')->assertOk()->json('vendas'))->keyBy('id');
        $this->assertCount(2, $vendas);
        $this->assertSame('4800.00', number_format((float) $vendas[$vendaVaca->id]['cpv'], 2, '.', ''));
        $this->assertSame('4700.00', number_format((float) $vendas[$vendaGta->id]['cpv'], 2, '.', ''));

        // ---- 2a.16 a Carteira, depois do worker: só o dinheiro das compras e vendas ----------
        $this->assertSame(0, DB::table('contas')->count());
        $this->assertSame(0, DB::table('lancamentos')->count(), 'antes do worker nada chega na Carteira');
        Efeitos::de(fn () => $this->processarEventos())
            ->exatamente(['contas' => 1, 'lancamentos' => 5], [], '2a.16 o worker leva as liquidações para a Carteira');
        $this->assertSame(0, DB::table('eventos_dominio')->where('status_consequencia', '!=', 'concluido')->count(), 'todo evento processado');
        $conta = DB::table('contas')->first();
        $this->assertSame('bovino', $conta->tipo);
        $lanc = DB::table('lancamentos')->orderBy('id')->get();
        // Na ordem em que as liquidações aconteceram: compra dos garrotes, das vacas, da vacina, venda da vaca, venda da GTA.
        $this->assertSame(['saida', 'saida', 'saida', 'entrada', 'entrada'], $lanc->pluck('tipo')->all());
        $this->assertSame(['14100.00', '12000.00', '128.00', '5600.00', '5900.00'], $lanc->pluck('valor')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());
        $this->assertSame(['automatico'], $lanc->pluck('origem')->unique()->all());
        // Saldo = 5.600,00 + 5.900,00 - (14.100,00 + 12.000,00 + 128,00): o rebanho existente não custou nada à Carteira.
        $saldo = $lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
        $this->assertSame('-14728.00', number_format($saldo, 2, '.', ''));
        // Rodar o worker de novo não muda nada.
        Efeitos::de(fn () => $this->processarEventos())->nadaNovo('2a.16 o worker de novo');

        // ---- 2a.17 o estado final do rebanho, pela rota de leitura ----------------------------
        $animais = collect($this->ler('/api/animais')->assertOk()->json('animais'));
        $this->assertCount(27, $animais);
        $this->assertSame(24, $animais->where('status', 'ativo')->count());
        $this->assertSame(3, $animais->where('status', 'vendido')->count());
        $this->assertSame(['a_sexar' => 2, 'sem_categoria' => 0], $this->ler('/api/animais')->json('pendencias'));
    }
}
