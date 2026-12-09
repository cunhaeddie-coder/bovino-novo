<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * JPa (DAp10, PG15), do zero ao manejo: do banco vazio, a fazenda configura a Pastagem, cadastra
 * três piquetes, compra 30 garrotes, forma o lote, divide-o entre dois piquetes, move os soltos,
 * coloca um solto no lote levando-o a um piquete, vê "hora de tirar", junta o lote, volta antes
 * do prazo de descanso e muda a conta do garrote. Só caminhos de uso: o usuário, a fazenda e o
 * titular nascem como em MontaElenco e tudo o mais é rota HTTP com a sessão do login. Cada passo
 * confere TODAS as tabelas e os eventos exatos (Efeitos); valores diferentes em tudo.
 *
 * O elenco: Rogério Albuquerque (produtor), "Fazenda Ponte de Pedra" (MS); fornecedor
 * "Gado Pantanal". Piquetes: Açude (10 alqueires, Marandu, aguenta 20, 30 de descanso, 7 de uso),
 * Grota (8 alqueires, Mombaça, aguenta 15, 25 e 12) e Cerrado (25 alqueires, Marandu, aguenta 40,
 * 45 e 20). Os 30 garrotes custam todos preços diferentes.
 *
 * O "hoje" anda com `Carbon::setTestNow`: 26/10, 27/10, 28/10, 29/10, 04/11 e 14/11/2026.
 *
 * | Passo | O que prova |
 * |---|---|
 * | pa.1 | a fazenda nasce sem nenhuma configuração; cada assunto grava uma linha de histórico |
 * | pa.2 | dois tipos de pastagem e três piquetes com o cadastro completo |
 * | pa.3 | 30 garrotes comprados, o aviso "30 sem piquete" |
 * | pa.4 | o lote de 26: a prévia diz 26 cabeças para 20 de capacidade; dividir 20 e 6 grava as duas partes |
 * | pa.5 | os 4 soltos vão ao Cerrado |
 * | pa.6 | colocar um solto no lote levando-o à Grota: lote e piquete na mesma ação |
 * | pa.7 | no 8º dia, "hora de tirar" no Açude: 20 dos 27 do lote |
 * | pa.8 | o lote inteiro vai ao Cerrado: junta o lote e o Açude e a Grota começam a descansar |
 * | pa.9 | a volta ao Açude antes do prazo: a prévia mostra 10 dias de 30 e o movimento grava `interrompido` |
 * | pa.10 | o garrote passa a contar 0,5: a lotação muda na hora; o movimento gravado não muda |
 */
class JPaManejoTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /** Avança o "hoje" e entra de novo: a sessão em cookie vence com o tempo. */
    private function hoje(string $momento): void
    {
        Carbon::setTestNow($momento);
        $this->entrar('rogerio@pontedepedra.test');
    }

    /** O item de um piquete pela lista (a leitura da tela de Manejo). */
    private function piquete(int $id): array
    {
        return collect($this->ler('/api/piquetes')->assertOk()->json('piquetes'))->firstWhere('id', $id);
    }

    /** @return list<array<string,mixed>> */
    private function avisos(): array
    {
        return $this->ler('/api/pastagem/avisos')->assertOk()->json('avisos');
    }

    public function test_jpa_do_banco_vazio_ate_o_manejo_dos_piquetes(): void
    {
        Carbon::setTestNow('2026-10-26 08:00:00');

        // ---- pa.0 o banco está vazio ------------------------------------------------------
        foreach (['usuarios', 'fazendas', 'animais', 'lotes', 'piquetes', 'movimentos_pastagem', 'configuracoes_fazenda', 'tipos_pastagem', 'eventos_dominio'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }
        $this->elencoDoProdutor('Rogério Albuquerque', 'rogerio@pontedepedra.test', 'Fazenda Ponte de Pedra', 'MS', '11144477735');
        $this->assertSame(['fazenda_criada'], DB::table('eventos_dominio')->pluck('tipo')->all(), 'só a fazenda criada pela rota gerou evento');

        // ---- pa.1 a configuração: nada vem preenchido; um assunto por vez ----------------------
        $config = $this->ler('/api/configuracoes')->assertOk()->json();
        $this->assertSame(['unidade_area', 'capacidade', 'categorias'], $config['faltam']);
        $this->assertNull($config['pastagem']['unidade_area']);
        $this->assertSame([], $config['tipos_pastagem']);
        $this->assertSame(0, DB::table('configuracoes_fazenda')->count(), 'ler não cria a linha');

        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $this->fazendaId, 'chave_idempotencia' => 'cfg-unidade', 'unidade_area' => 'alqueire_paulista',
        ])->assertOk()->assertJsonPath('reenvio_detectado', false)->assertJsonPath('faltam', ['capacidade', 'categorias']))
            ->exatamente(['configuracao_fazenda_historico' => 1, 'configuracoes_fazenda' => 1], ['configuracao_fazenda_alterada'], 'pa.1 a unidade de área');
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $this->fazendaId, 'chave_idempotencia' => 'cfg-capacidade', 'capacidade_estacao' => 'media_ano',
        ])->assertOk()->assertJsonPath('faltam', ['categorias']))
            ->exatamente(['configuracao_fazenda_historico' => 1], ['configuracao_fazenda_alterada'], 'pa.1 a capacidade pela média do ano');
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $this->fazendaId, 'chave_idempotencia' => 'cfg-categorias', 'conta_bezerro' => 0, 'conta_jovem' => 1,
        ])->assertOk()->assertJsonPath('faltam', []))
            ->exatamente(['configuracao_fazenda_historico' => 1], ['configuracao_fazenda_alterada'], 'pa.1 o que cada categoria conta');
        $config = $this->ler('/api/configuracoes')->assertOk()->json();
        $this->assertSame('alqueire_paulista', $config['pastagem']['unidade_area']);
        $this->assertSame('media_ano', $config['pastagem']['capacidade_estacao']);
        $this->assertEquals(0, $config['pastagem']['conta_bezerro']);
        $this->assertEquals(1, $config['pastagem']['conta_jovem']);
        // Reenvio com a mesma chave: sem rastro.
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $this->fazendaId, 'chave_idempotencia' => 'cfg-categorias', 'conta_bezerro' => 0, 'conta_jovem' => 1,
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('pa.1 reenvio da configuração');

        // ---- pa.2 os tipos de pastagem e os três piquetes ----------------------------------------
        foreach ([['Marandu', 'tipo-marandu'], ['Mombaça', 'tipo-mombaca']] as [$nome, $chave]) {
            Efeitos::de(fn () => $this->acao('/api/configuracoes/tipos-pastagem', ['nome' => $nome, 'chave_idempotencia' => $chave])->assertCreated())
                ->exatamente(['configuracao_fazenda_historico' => 1, 'tipos_pastagem' => 1], ['tipo_pastagem_criado'], "pa.2 o tipo {$nome}");
        }
        $marandu = (int) DB::table('tipos_pastagem')->where('nome', 'Marandu')->value('id');
        $mombaca = (int) DB::table('tipos_pastagem')->where('nome', 'Mombaça')->value('id');

        $cadastro = [
            ['Açude', 10, $marandu, 20, 30, 7],
            ['Grota', 8, $mombaca, 15, 25, 12],
            ['Cerrado', 25, $marandu, 40, 45, 20],
        ];
        foreach ($cadastro as [$nome, $tamanho, $tipo, $capacidade, $descanso, $uso]) {
            Efeitos::de(fn () => $this->acao('/api/piquetes', [
                'nome' => $nome, 'tamanho' => $tamanho, 'tipo_pastagem_id' => $tipo, 'capacidade_media' => $capacidade,
                'dias_descanso' => $descanso, 'dias_uso' => $uso, 'chave_idempotencia' => "piquete-{$nome}",
            ])->assertCreated()->assertJsonPath('reenvio_detectado', false))
                ->exatamente(['piquete_historico' => 1, 'piquetes' => 1], ['piquete_cadastrado'], "pa.2 o piquete {$nome}");
        }
        $acude = (int) DB::table('piquetes')->where('nome', 'Açude')->value('id');
        $grota = (int) DB::table('piquetes')->where('nome', 'Grota')->value('id');
        $cerrado = (int) DB::table('piquetes')->where('nome', 'Cerrado')->value('id');
        $lista = $this->ler('/api/piquetes')->assertOk();
        $this->assertSame(['Açude', 'Cerrado', 'Grota'], array_column($lista->json('piquetes'), 'nome'));
        $this->assertSame(0, $lista->json('sem_piquete'));
        $a = $this->piquete($acude);
        $this->assertSame('disponivel', $a['situacao']['codigo'], 'nunca recebeu gado');
        $this->assertSame([], $a['falta_informar']);
        $this->assertEquals(10, $a['tamanho']);
        $this->assertSame('alqueire_paulista', $a['tamanho_unidade']);
        $this->assertEquals(24.2, $a['tamanho_hectares']);
        $this->assertSame(['id' => $marandu, 'nome' => 'Marandu', 'arquivado' => false], $a['tipo']);
        $this->assertEquals(20, $a['ocupacao']['capacidade_hoje']);
        $this->assertSame([], $this->avisos(), 'sem animais não há aviso');

        // ---- pa.3 a compra de 30 garrotes: o aviso "30 sem piquete" -----------------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Gado Pantanal', 'chave_idempotencia' => 'forn-1'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], 'pa.3 o fornecedor');
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        // 30 garrotes, um grupo para cada preço (todos diferentes): 2.100,00 + 17,50 x n.
        $precos = array_map(fn (int $n) => number_format(2100 + 17.5 * $n, 2, '.', ''), range(0, 29));
        $grupos = array_map(fn (string $p) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $p], $precos);
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-10-26 08:00:00', 'chave_idempotencia' => 'compra-30', 'grupos' => $grupos,
        ])->assertCreated())
            ->exatamente(['animais' => 30, 'compra_itens' => 30, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], 'pa.3 a compra dos 30 garrotes');
        $garrotes = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(30, $garrotes);
        $this->assertSame(30, DB::table('animais')->whereNull('piquete_id')->count());
        $this->assertSame([['tipo' => 'sem_piquete', 'quantidade' => 30]], $this->avisos());
        $this->assertSame(30, $this->ler('/api/piquetes')->json('sem_piquete'));

        // ---- pa.4 o lote de 26 e a divisão entre o Açude e a Grota ------------------------------
        $doLote = array_slice($garrotes, 0, 26);
        $soltos = array_slice($garrotes, 26); // 27..30 (ids na ordem da compra)
        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Garrotes', 'animal_ids' => $doLote, 'chave_idempotencia' => 'lote-criar'])->assertCreated()->assertJsonPath('lote.qtd_animais', 26))
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], 'pa.4 criar o lote');
        $lote = (int) DB::table('lotes')->where('nome', 'Garrotes')->value('id');

        $this->hoje('2026-10-27 08:30:00');
        $selecaoLote = ['tipo' => 'lote', 'lote_id' => $lote];
        // A prévia do lote inteiro no Açude: 26 cabeças para 20 de capacidade (o aviso do desenho 11). Não grava nada.
        $previa = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos/previa', [
            'data' => '2026-10-27', 'selecao' => $selecaoLote, 'destinos' => [['piquete_id' => $acude]],
        ])->assertOk()->json());
        $previa->nadaNovo('pa.4 a prévia não grava nada');
        $p = $previa->retorno;
        $this->assertSame(26, $p['selecao']['quantidade']);
        $this->assertEquals(26, $p['selecao']['cabecas_adultas']);
        $this->assertSame($doLote, $p['destinos'][0]['animal_ids']);
        $this->assertEquals(26, $p['destinos'][0]['cabecas_adultas_depois']);
        $this->assertSame(20, $p['destinos'][0]['capacidade_hoje']);
        $this->assertTrue($p['destinos'][0]['acima']);
        $this->assertSame('primeira_entrada', $p['destinos'][0]['descanso']);
        $this->assertSame([], $p['ficam']);

        // O produtor escolhe dividir: 20 no Açude e o resto (6) na Grota. A prévia mostra os números escolhidos.
        $divisao = [['piquete_id' => $acude, 'quantidade' => 20], ['piquete_id' => $grota]];
        $previa = $this->acao('/api/pastagem/movimentos/previa', ['data' => '2026-10-27', 'selecao' => $selecaoLote, 'destinos' => $divisao])->assertOk()->json();
        $this->assertSame([20, 6], array_column($previa['destinos'], 'quantidade'));
        $this->assertSame(array_slice($doLote, 0, 20), $previa['destinos'][0]['animal_ids']);
        $this->assertSame(array_slice($doLote, 20), $previa['destinos'][1]['animal_ids']);
        $this->assertEquals([20, 6], array_column($previa['destinos'], 'cabecas_adultas_depois'));
        $this->assertSame([false, false], array_column($previa['destinos'], 'acima'));

        $movimento = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-10-27', 'chave_idempotencia' => 'mov-dividir', 'selecao' => $selecaoLote, 'destinos' => $divisao,
        ])->assertCreated()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['movimento_pastagem_animais' => 26, 'movimento_pastagem_destinos' => 2, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pa.4 dividir o lote: 20 no Açude e 6 na Grota');
        $mov1 = $movimento->retorno->json('movimento');
        $this->assertSame(26, $mov1['quantidade']);
        $this->assertSame([$acude, $grota], array_column($mov1['destinos'], 'piquete_id'));
        $this->assertSame([20, 6], array_column($mov1['destinos'], 'quantidade'));
        $this->assertSame(['primeira_entrada', 'primeira_entrada'], array_column($mov1['destinos'], 'descanso'));
        $this->assertSame([['piquete_id' => null, 'nome' => null, 'quantidade' => 26]], $mov1['origens']);
        $this->assertSame($lote, $mov1['lote']['id']);
        $this->assertNull($mov1['desfeito']);
        // O sistema escolheu pelo id e guardou quais foram.
        $this->assertSame(array_slice($doLote, 0, 20), DB::table('animais')->where('piquete_id', $acude)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(array_slice($doLote, 20), DB::table('animais')->where('piquete_id', $grota)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(26, DB::table('movimento_pastagem_animais')->where('movimento_id', $mov1['id'])->whereNull('piquete_origem_id')->count());
        // Reenvio com a mesma chave: o mesmo movimento, sem rastro.
        Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-10-27', 'chave_idempotencia' => 'mov-dividir', 'selecao' => $selecaoLote, 'destinos' => $divisao,
        ])->assertOk()->assertJsonPath('reenvio_detectado', true)->assertJsonPath('movimento.id', $mov1['id']))->nadaNovo('pa.4 reenvio do movimento');
        // O Manejo mostra as duas partes; Lotes mostra "em 2 piquetes".
        $a = $this->piquete($acude);
        $g = $this->piquete($grota);
        $this->assertSame('em_uso', $a['situacao']['codigo']);
        $this->assertSame('2026-10-27', $a['situacao']['desde']);
        $this->assertSame(7, $a['situacao']['prazo']);
        $this->assertSame([['lote_id' => $lote, 'nome' => 'Garrotes', 'quantidade' => 20, 'total_do_lote' => 26]], $a['ocupacao']['por_lote']);
        $this->assertSame([['lote_id' => $lote, 'nome' => 'Garrotes', 'quantidade' => 6, 'total_do_lote' => 26]], $g['ocupacao']['por_lote']);
        $this->assertEquals(20, $a['ocupacao']['cabecas_adultas']);
        $this->assertFalse($a['ocupacao']['acima']);
        $this->assertEquals(6, $g['ocupacao']['cabecas_adultas']);
        $resumo = $this->ler("/api/lotes/{$lote}")->assertOk()->json('lote');
        $this->assertSame([['piquete_id' => $acude, 'nome' => 'Açude', 'quantidade' => 20], ['piquete_id' => $grota, 'nome' => 'Grota', 'quantidade' => 6]], $resumo['piquetes']);
        $this->assertSame(0, $resumo['sem_piquete']);
        $this->assertSame([['tipo' => 'sem_piquete', 'quantidade' => 4]], $this->avisos());

        // ---- pa.5 os 4 soltos vão ao Cerrado -------------------------------------------------------
        $this->hoje('2026-10-28 09:00:00');
        $mov2 = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-10-28', 'chave_idempotencia' => 'mov-soltos', 'selecao' => ['tipo' => 'animais', 'animal_ids' => $soltos], 'destinos' => [['piquete_id' => $cerrado]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 4, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pa.5 os soltos no Cerrado')
            ->retorno->json('movimento');
        $this->assertNull($mov2['lote']);
        $this->assertSame(4, $mov2['quantidade']);
        $this->assertSame('primeira_entrada', $mov2['destinos'][0]['descanso']);
        $this->assertSame(4, DB::table('animais')->where('piquete_id', $cerrado)->count());
        $this->assertSame([], $this->avisos());

        // ---- pa.6 colocar um solto no lote levando-o à Grota ------------------------------------------
        $this->hoje('2026-10-29 10:00:00');
        $colocado = $soltos[0];
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/colocar", [
            'animal_ids' => [$colocado], 'levar_para_piquete_id' => $grota, 'chave_idempotencia' => 'colocar-1',
        ])->assertOk()->assertJsonPath('lote.qtd_animais', 27))
            ->exatamente(
                ['lote_historico' => 1, 'movimento_pastagem_animais' => 1, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1],
                ['lote_animais_colocados', 'animais_movidos'],
                'pa.6 colocar no lote levando à Grota'
            );
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $colocado)->value('lote_id'));
        $this->assertSame($grota, (int) DB::table('animais')->where('id', $colocado)->value('piquete_id'));
        $mov3 = DB::table('movimentos_pastagem')->orderByDesc('id')->first();
        $this->assertSame('colocar-1:levar', $mov3->chave_idempotencia);
        $this->assertSame($lote, (int) $mov3->lote_id);
        $this->assertSame('2026-10-29', Carbon::parse($mov3->data)->toDateString());
        $origem = DB::table('movimento_pastagem_animais')->where('movimento_id', $mov3->id)->first();
        $this->assertSame($cerrado, (int) $origem->piquete_origem_id, 'o solto estava no Cerrado');
        $resumo = $this->ler("/api/lotes/{$lote}")->assertOk()->json('lote');
        $this->assertSame([['piquete_id' => $acude, 'nome' => 'Açude', 'quantidade' => 20], ['piquete_id' => $grota, 'nome' => 'Grota', 'quantidade' => 7]], $resumo['piquetes']);
        // O Cerrado ficou com 3 soltos; a Grota, com 7 do lote.
        $this->assertSame(3, DB::table('animais')->where('piquete_id', $cerrado)->count());
        $this->assertSame(7, DB::table('animais')->where('piquete_id', $grota)->count());
        // Reenvio do colocar: nada novo.
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/colocar", [
            'animal_ids' => [$colocado], 'levar_para_piquete_id' => $grota, 'chave_idempotencia' => 'colocar-1',
        ])->assertOk())->nadaNovo('pa.6 reenvio do colocar');

        // ---- pa.7 no 8º dia, "hora de tirar" no Açude: 20 dos 27 do lote ---------------------------------
        $this->hoje('2026-11-03 08:00:00'); // 7 dias em uso: ainda não passou do prazo
        $this->assertSame([], $this->avisos(), 'no 7º dia o prazo de uso ainda não passou');
        $this->hoje('2026-11-04 08:00:00');
        $this->assertSame(
            [['tipo' => 'hora_de_tirar', 'piquete_id' => $acude, 'nome' => 'Açude', 'dias_em_uso' => 8, 'dias_uso' => 7,
                'por_lote' => [['lote_id' => $lote, 'nome' => 'Garrotes', 'quantidade' => 20, 'total_do_lote' => 27]]]],
            $this->avisos()
        );

        // ---- pa.8 o lote inteiro vai ao Cerrado: junta, e o Açude e a Grota começam a descansar -----------
        $ativos = DB::table('animais')->where('lote_id', $lote)->where('status', 'ativo')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertCount(27, $ativos);
        $previa = $this->acao('/api/pastagem/movimentos/previa', ['data' => '2026-11-04', 'selecao' => $selecaoLote, 'destinos' => [['piquete_id' => $cerrado]]])->assertOk()->json();
        $this->assertSame(27, $previa['selecao']['quantidade']);
        $this->assertSame(27, $previa['destinos'][0]['quantidade']);
        $this->assertEquals(30, $previa['destinos'][0]['cabecas_adultas_depois'], '3 soltos que ficam + 27');
        $this->assertSame(40, $previa['destinos'][0]['capacidade_hoje']);
        $this->assertFalse($previa['destinos'][0]['acima']);
        $this->assertSame('ja_ocupado', $previa['destinos'][0]['descanso'], 'o Cerrado já tem gado');

        $mov4 = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-11-04', 'chave_idempotencia' => 'mov-juntar', 'selecao' => $selecaoLote, 'destinos' => [['piquete_id' => $cerrado]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 27, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pa.8 o lote inteiro no Cerrado')
            ->retorno->json('movimento');
        $this->assertSame('ja_ocupado', $mov4['destinos'][0]['descanso']);
        $this->assertEquals([[$acude, 20], [$grota, 7]], array_map(fn ($o) => [$o['piquete_id'], $o['quantidade']], $mov4['origens']));
        $this->assertSame(30, DB::table('animais')->where('piquete_id', $cerrado)->count());
        $resumo = $this->ler("/api/lotes/{$lote}")->assertOk()->json('lote');
        $this->assertSame([['piquete_id' => $cerrado, 'nome' => 'Cerrado', 'quantidade' => 27]], $resumo['piquetes'], 'o lote se juntou');
        $a = $this->piquete($acude);
        $g = $this->piquete($grota);
        $this->assertSame(['em_descanso', '2026-11-04', 0, 30], [$a['situacao']['codigo'], $a['situacao']['desde'], $a['situacao']['dias'], $a['situacao']['prazo']]);
        $this->assertSame(['em_descanso', '2026-11-04', 0, 25], [$g['situacao']['codigo'], $g['situacao']['desde'], $g['situacao']['dias'], $g['situacao']['prazo']]);
        $this->assertSame(0, $a['ocupacao']['cabecas_adultas']);
        $this->assertSame([], $this->avisos(), 'ninguém acima, ninguém em uso além do prazo, ninguém solto');

        // ---- pa.9 a volta ao Açude antes do prazo: 10 dias de 30 --------------------------------------------
        $this->hoje('2026-11-14 08:00:00');
        $this->assertSame('em_descanso', $this->piquete($acude)['situacao']['codigo']);
        $this->assertSame(10, $this->piquete($acude)['situacao']['dias']);
        $previa = $this->acao('/api/pastagem/movimentos/previa', ['data' => '2026-11-14', 'selecao' => $selecaoLote, 'destinos' => [['piquete_id' => $acude]]])->assertOk()->json();
        $this->assertSame(['interrompido', 10, 30], [$previa['destinos'][0]['descanso'], $previa['destinos'][0]['dias_vazio'], $previa['destinos'][0]['prazo_descanso']]);
        $this->assertEquals(27, $previa['destinos'][0]['cabecas_adultas_depois']);
        $this->assertTrue($previa['destinos'][0]['acima'], '27 cabeças para 20 de capacidade');
        $mov5 = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-11-14', 'chave_idempotencia' => 'mov-voltar', 'selecao' => $selecaoLote, 'destinos' => [['piquete_id' => $acude]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 27, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pa.9 a volta ao Açude antes do prazo')
            ->retorno->json('movimento');
        $this->assertSame(['interrompido', 10, 30], [$mov5['destinos'][0]['descanso'], $mov5['destinos'][0]['dias_vazio'], $mov5['destinos'][0]['prazo_descanso']]);
        $gravado = DB::table('movimento_pastagem_destinos')->where('movimento_id', $mov5['id'])->first();
        $this->assertSame(['interrompido', 10, 30], [$gravado->descanso, (int) $gravado->dias_vazio, (int) $gravado->prazo_descanso], 'gravado no movimento');
        $this->assertSame([[$cerrado, 27]], array_map(fn ($o) => [$o['piquete_id'], $o['quantidade']], $mov5['origens']));
        $this->assertSame('em_uso', $this->piquete($acude)['situacao']['codigo']);
        $this->assertSame('2026-11-14', $this->piquete($acude)['situacao']['desde']);
        $avisos = $this->avisos();
        $this->assertSame(['acima_da_capacidade'], array_column($avisos, 'tipo'));
        $this->assertEquals([27, 20], [$avisos[0]['cabecas_adultas'], $avisos[0]['capacidade_hoje']]);

        // ---- pa.10 o garrote passa a contar meio: a lotação muda, o gravado não ----------------------------
        $antes = array_map(fn ($m) => ['id' => $m['id'], 'destinos' => $m['destinos'], 'origens' => $m['origens'], 'quantidade' => $m['quantidade']],
            $this->ler('/api/pastagem/movimentos')->assertOk()->json('movimentos'));
        $this->assertCount(5, $antes);
        $this->assertEquals(3, $this->piquete($cerrado)['ocupacao']['cabecas_adultas']);
        $this->assertEquals(27, $this->piquete($acude)['ocupacao']['cabecas_adultas']);
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/pastagem', [
            'fazenda_id' => $this->fazendaId, 'chave_idempotencia' => 'cfg-meio', 'conta_jovem' => 0.5,
        ])->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente(['configuracao_fazenda_historico' => 1], ['configuracao_fazenda_alterada'], 'pa.10 o garrote passa a contar 0,5');
        $this->assertEquals(1.5, $this->piquete($cerrado)['ocupacao']['cabecas_adultas'], 'a lotação do Cerrado muda na hora');
        $this->assertEquals(13.5, $this->piquete($acude)['ocupacao']['cabecas_adultas']);
        $this->assertFalse($this->piquete($acude)['ocupacao']['acima'], '13,5 para 20: deixou de estar acima');
        $this->assertSame([], $this->avisos());
        $depois = array_map(fn ($m) => ['id' => $m['id'], 'destinos' => $m['destinos'], 'origens' => $m['origens'], 'quantidade' => $m['quantidade']],
            $this->ler('/api/pastagem/movimentos')->assertOk()->json('movimentos'));
        $this->assertSame($antes, $depois, 'o movimento gravado não muda');
        $historico = DB::table('configuracao_fazenda_historico')->orderByDesc('id')->first();
        $this->assertSame('categorias', $historico->assunto);
        $this->assertEquals(['conta_jovem' => [1, 0.5]], json_decode($historico->alteracoes, true));
    }
}
