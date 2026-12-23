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
 *
 * Frase dos acertos (DAc10) -> passo e asserção:
 *
 * | Achado | Frase | Passo | Asserção |
 * |---|---|---|---|
 * | B6 | a vacina tem unidade (dose) e estoque com entrada e saída | 2a.7, 2a.10 | movimentos +20, depois -3; soma 17 = saldo |
 * | B9 | a Saúde mostra o insumo, a unidade e os animais inteiros | 2a.10 | `GET /api/eventos-saude`: dose, 3, três vacas |
 * | P3, P4 | o boi do rebanho existente ganha nome e marca de rufião | 2a.10a | +1 trilha e `nome_do_animal_alterado`; +1 trilha e `funcao_reprodutiva_marcada`; sem marca, 422 sem rastro |
 * | P3 (a) | só rufião ou touro monta: bezerro e garrote futuro touro recusados | 2a.11 | 422 sem rastro nos dois |
 * | P10 (a) | o parto previsto conta do cio (02/05/2026), não do exame | 2a.11 | `2027-02-18`, `base_parto = cio` |
 * | B10 | a ficha do animal traz cio, quem montou, prenhez e a trilha | 2a.11 | ficha da vaca (prenhez, cio com Faísca); ficha de Faísca (marca, nome, montou) |
 * | B13 | pagos e recebidos batem com a Carteira | 2a.16 | pago 26.228,00 (14.100,00 + 12.000,00 + 128,00); recebido 11.500,00 (5.600,00 + 5.900,00); diferença -14.728,00 |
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
        $this->assertSame(['fazenda_criada'], DB::table('eventos_dominio')->pluck('tipo')->all(), 'criar a fazenda pela rota gera só o evento fazenda_criada; cadastrar e entrar não geram evento');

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
        $this->assertEquals(['a_sexar' => 5, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $pend);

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
        $this->assertEquals(['a_sexar' => 0, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $this->ler('/api/animais')->json('pendencias'));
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
        $this->assertEquals(['a_sexar' => 2, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $this->ler('/api/animais')->json('pendencias'));

        // ---- 2a.7 compra de insumo (a vacina), do fornecedor B: 20 doses a R$ 6,40 -------------
        Efeitos::de(fn () => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornB, 'data_compra' => '2026-04-15 10:00:00', 'chave_idempotencia' => 'compra-vacina',
            'itens' => [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 6.40]],
        ])->assertCreated())
            ->exatamente([
                'compra_insumo_itens' => 1, 'compras_insumo' => 1, 'formas_pagamento' => 1, 'insumos' => 1, 'obrigacoes_financeiras' => 1,
            ], ['forma_pagamento_liquidada', 'compra_insumo_concluida'], '2a.7 compra de insumo');
        $vacina = $this->ler('/api/insumos')->assertOk()->json('insumos.0');
        $this->assertSame('Vacina contra aftosa', $vacina['nome']);
        $this->assertEquals(20, $vacina['quantidade']);
        $this->assertSame('dose', $vacina['unidade']);
        // O estoque da vacina (B6): um só movimento, a compra de +20, e a soma é o saldo.
        $estoque = $this->ler("/api/insumos/{$vacina['id']}")->assertOk()->json();
        $this->assertSame(['compra'], array_column($estoque['movimentos'], 'tipo'));
        $this->assertSame(['20.00'], array_column($estoque['movimentos'], 'quantidade'));
        $this->assertSame('20.00', $estoque['soma_dos_movimentos']);
        $this->assertSame('Casa Veterinária Cerrado', $estoque['movimentos'][0]['fornecedor']);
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

        // ---- 2a.9a cadastrar o piquete (Pastagem) --------------------------------------------
        Efeitos::de(fn () => $this->acao('/api/piquetes', [
            'nome' => 'Piquete do Açude', 'dias_descanso' => 35, 'chave_idempotencia' => 'piquete-1',
        ])->assertCreated())
            ->exatamente(['piquetes' => 1, 'piquete_historico' => 1], ['piquete_cadastrado'], '2a.9a o piquete cadastrado');
        $acude = (int) DB::table('piquetes')->where('nome', 'Piquete do Açude')->value('id');

        // ---- 2a.9b mover o lote inteiro para o piquete ---------------------------------------
        $doLote = DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->orderBy('id')->pluck('id')->all();
        Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-04-20', 'chave_idempotencia' => 'mover-1',
            'selecao' => ['tipo' => 'lote', 'lote_id' => $lote],
            'destinos' => [['piquete_id' => $acude]],
        ])->assertCreated())
            ->exatamente(
                ['movimentos_pastagem' => 1, 'movimento_pastagem_destinos' => 1, 'movimento_pastagem_animais' => count($doLote)],
                ['animais_movidos'],
                '2a.9b o lote inteiro no piquete'
            );
        $this->assertSame(count($doLote), DB::table('animais')->whereIn('id', $doLote)->where('piquete_id', $acude)->count(), 'cada animal do lote fica no piquete');
        $this->assertSame('primeira_entrada', DB::table('movimento_pastagem_destinos')->value('descanso'));

        // ---- 2a.10 vacinar 3 vacas (Saúde): 3 doses saem do estoque da vacina -----------------
        Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$vacas[2], $vacas[3], $vacas[4]], 'insumo_id' => $vacina['id'], 'quantidade' => 3,
            'descricao' => 'Vacinação contra aftosa', 'data_aplicacao' => '2026-04-25 08:00:00', 'chave_idempotencia' => 'saude-1',
        ])->assertCreated())
            ->exatamente(['consumos_insumo' => 1, 'eventos_saude' => 1], ['consumo_insumo_registrado', 'evento_saude_registrado'], '2a.10 vacinar três vacas');
        $this->assertEquals(17, DB::table('insumos')->where('id', $vacina['id'])->value('quantidade'));
        $this->assertSame([$vacas[2], $vacas[3], $vacas[4]], json_decode(DB::table('eventos_saude')->value('animal_ids'), true), 'as 3 vacas do rebanho existente');
        // B6: o estoque com a compra (+20) e o uso (-3); a soma dos movimentos é o saldo (17).
        $estoque = $this->ler("/api/insumos/{$vacina['id']}")->assertOk()->json();
        $this->assertSame(['uso', 'compra'], array_column($estoque['movimentos'], 'tipo'));
        $this->assertSame(['-3.00', '20.00'], array_column($estoque['movimentos'], 'quantidade'));
        $this->assertSame('17.00', $estoque['soma_dos_movimentos']);
        $this->assertEquals(17, $estoque['insumo']['quantidade']);
        $this->assertSame(3, $estoque['movimentos'][0]['animais']);
        // B9: a lista da Saúde traz o insumo com a unidade, a quantidade e os 3 animais inteiros.
        $eventoSaude = $this->ler('/api/eventos-saude')->assertOk()->json('eventos.0');
        $this->assertSame('Vacina contra aftosa', $eventoSaude['insumo']['nome']);
        $this->assertSame('dose', $eventoSaude['insumo']['unidade']);
        $this->assertEquals(3, $eventoSaude['quantidade']);
        $this->assertSame([$vacas[2], $vacas[3], $vacas[4]], array_column($eventoSaude['animais'], 'id'));
        $this->assertSame(['femea'], array_values(array_unique(array_column($eventoSaude['animais'], 'sexo'))));

        // ---- 2a.10a o rebanho existente de 1 boi, que o produtor chama de "Faísca" e marca rufião ---
        Efeitos::de(fn () => $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-04-28', 'chave_idempotencia' => 'rebanho-boi',
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '6300.00']],
        ])->assertCreated()->assertJsonPath('entrada.valor_total_declarado', '6300.00'))
            ->exatamente(['animais' => 1, 'entrada_patrimonio_inicial_animais' => 1, 'entradas_patrimonio_inicial' => 1], ['patrimonio_inicial_registrado'], '2a.10a o boi do rebanho existente');
        $faisca = (int) DB::table('animais')->where('custo_aquisicao', '6300.00')->value('id');
        $this->assertSame(['macho', 'adulto', 'patrimonio_inicial'], [DB::table('animais')->where('id', $faisca)->value('sexo'), DB::table('animais')->where('id', $faisca)->value('categoria'), DB::table('animais')->where('id', $faisca)->value('tipo_origem')]);
        // Antes da marca, o boi não monta: recusado, sem rastro.
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $vacas[1], 'rufiao_id' => $faisca, 'data_marcacao' => '2026-05-02 06:30:00', 'chave_idempotencia' => 'cio-sem-marca',
        ])->assertStatus(422))->nadaNovo('2a.10a o boi sem marca recusado em Quem montou');
        // P4: o nome.
        Efeitos::de(fn () => $this->acao("/api/animais/{$faisca}/nome", ['nome' => 'Faísca', 'chave_idempotencia' => 'nome-faisca'])->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['animal_cadastro_historico' => 1], ['nome_do_animal_alterado'], '2a.10a o nome do boi');
        $this->assertSame('Faísca', DB::table('animais')->where('id', $faisca)->value('nome'));
        Efeitos::de(fn () => $this->acao("/api/animais/{$faisca}/nome", ['nome' => 'Faísca', 'chave_idempotencia' => 'nome-faisca'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('2a.10a reenvio do nome');
        // P3: a marca de rufião.
        Efeitos::de(fn () => $this->acao("/api/animais/{$faisca}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'marca-faisca'])->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_marcada'], '2a.10a a marca de rufião');
        $this->assertSame('rufiao', DB::table('animais')->where('id', $faisca)->value('funcao_reprodutiva'));
        Efeitos::de(fn () => $this->acao("/api/animais/{$faisca}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'marca-faisca'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('2a.10a reenvio da marca');
        // Um garrote do lote é marcado futuro touro (a marca de quem ainda vai servir).
        Efeitos::de(fn () => $this->acao("/api/animais/{$garrotes[3]}/funcao-reprodutiva", ['funcao' => 'touro', 'chave_idempotencia' => 'marca-garrote'])->assertOk())
            ->exatamente(['animal_cadastro_historico' => 1], ['funcao_reprodutiva_marcada'], '2a.10a garrote futuro touro');
        $this->assertSame('touro', DB::table('animais')->where('id', $garrotes[3])->value('funcao_reprodutiva'));

        // ---- 2a.11 Reprodução: marcar o cio e confirmar a prenhez de uma vaca ------------------
        $rufiao = $faisca; // o boi adulto marcado rufião em 2a.10a
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $vacas[1], 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-05-02 06:30:00', 'chave_idempotencia' => 'cio-1',
        ])->assertCreated())
            ->exatamente(['marcacoes_cio' => 1], ['marcacao_cio_registrada'], '2a.11 marcar o cio');
        Efeitos::de(fn () => $this->acao('/api/confirmacoes-prenhez', [
            'vaca_id' => $vacas[1], 'resultado' => 'positivo', 'tipo_exame' => 'ultrassom', 'data_confirmacao' => '2026-06-04 09:00:00', 'chave_idempotencia' => 'prenhez-1',
        ])->assertCreated())
            ->exatamente(['confirmacoes_prenhez' => 1], ['confirmacao_prenhez_registrada'], '2a.11 confirmar a prenhez');
        // P10 (a): o parto previsto conta do cio de 02/05/2026 (+ 292 dias, Nelore), não do exame de 04/06/2026.
        $prenhez = DB::table('confirmacoes_prenhez')->first();
        $this->assertSame('2027-02-18', substr($prenhez->data_parto_estimada, 0, 10), '2/5/2026 + 292 dias (Nelore)');
        $this->assertSame('cio', $prenhez->base_parto);
        $this->assertSame('2026-05-02', substr($prenhez->data_base_parto, 0, 10));
        // Quem montou só pode ser boi rufião ou touro: o bezerro e o garrote futuro touro são recusados, sem rastro.
        foreach ([['bezerro', $bezerros[0]], ['garrote futuro touro', $garrotes[3]]] as [$quem, $id]) {
            Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
                'vaca_id' => $vacas[1], 'rufiao_id' => $id, 'data_marcacao' => '2026-05-04 06:30:00', 'chave_idempotencia' => "cio-recusado-{$quem}",
            ])->assertStatus(422))->nadaNovo("2a.11 {$quem} recusado em Quem montou");
        }
        // B10: a ficha da vaca (a prenhez e o cio, com quem montou) e a ficha de Faísca (a trilha e o que montou).
        $fichaVaca = $this->ler("/api/animais/{$vacas[1]}")->assertOk()->json();
        $this->assertSame(['prenhez', 'cio'], array_column($fichaVaca['historico'], 'tipo'));
        $this->assertSame('2027-02-18', $fichaVaca['historico'][0]['data_parto_estimada']);
        $this->assertSame('cio', $fichaVaca['historico'][0]['base_parto']);
        $this->assertSame($faisca, $fichaVaca['historico'][1]['quem_montou']['id']);
        $this->assertSame('Faísca', $fichaVaca['historico'][1]['quem_montou']['nome']);
        $fichaBoi = $this->ler("/api/animais/{$faisca}")->assertOk()->json();
        $this->assertSame('Faísca', $fichaBoi['animal']['nome']);
        $this->assertSame('rufiao', $fichaBoi['animal']['funcao_reprodutiva']);
        $this->assertSame(['cadastro', 'cadastro', 'montou'], array_column($fichaBoi['historico'], 'tipo'));
        $this->assertSame(['funcao_reprodutiva' => 'rufiao'], $fichaBoi['historico'][0]['depois']);
        $this->assertSame(['nome' => 'Faísca'], $fichaBoi['historico'][1]['depois']);
        $this->assertSame($vacas[1], $fichaBoi['historico'][2]['vaca']['id']);
        // A Reprodução só aceita sexo conhecido: a cria "a sexar" da compra é recusada, sem rastro.
        $criaASexar = $pares[1]->id;
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $criaASexar, 'rufiao_id' => $faisca, 'data_marcacao' => '2026-05-03 06:30:00', 'chave_idempotencia' => 'cio-recusado',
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
        ])->assertCreated())->exatamente(['gtas' => 1], ['gta_emitida'], '2a.13 emitir a GTA');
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
        // B13: pagos e recebidos da fazenda; a diferença é o saldo da Carteira (o titular só tem esta fazenda).
        $pagos = $this->ler('/api/pagos-e-recebidos')->assertOk()->json();
        $this->assertCount(5, $pagos['itens']);
        $this->assertSame('26228.00', $pagos['total_pago']);
        $this->assertSame('11500.00', $pagos['total_recebido']);
        $this->assertSame(['recebido', 'recebido', 'pago', 'pago', 'pago'], array_column($pagos['itens'], 'direcao'));
        $this->assertSame(['venda', 'venda', 'compra_insumo', 'compra', 'compra'], array_map(fn ($i) => $i['origem']['tipo'], $pagos['itens']));
        $this->assertSame('Casa Veterinária Cerrado', $pagos['itens'][2]['origem']['outra_parte']);
        $this->assertSame('-14728.00', number_format((float) $pagos['total_recebido'] - (float) $pagos['total_pago'], 2, '.', ''), 'igual ao saldo da Carteira');
        // Rodar o worker de novo não muda nada.
        Efeitos::de(fn () => $this->processarEventos())->nadaNovo('2a.16 o worker de novo');

        // ---- 2a.17 o estado final do rebanho, pela rota de leitura ----------------------------
        $animais = collect($this->ler('/api/animais')->assertOk()->json('animais'));
        $this->assertCount(28, $animais);
        $this->assertSame(25, $animais->where('status', 'ativo')->count());
        $this->assertSame(3, $animais->where('status', 'vendido')->count());
        $this->assertEquals(['a_sexar' => 2, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $this->ler('/api/animais')->json('pendencias'));
    }
}
