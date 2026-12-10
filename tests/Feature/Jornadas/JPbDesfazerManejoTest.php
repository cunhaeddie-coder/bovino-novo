<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * JPb (DAp10, DAp13, PG15), desfazer no manejo: do banco vazio e pelas rotas. Um movimento
 * errado dividido e desfeito de uma vez; a venda tirando os animais do piquete sozinha e o
 * descanso contando da data da venda; a correção que devolve um animal (e a recusada com o
 * piquete arquivado, Q2); arquivar com animal dentro recusado; excluir o piquete nunca usado;
 * o incêndio sem mudar a situação; o desfazer recusado depois da venda; o piquete de origem
 * arquivado depois de um movimento (o desfazer recusado, o piquete reativado, o desfazer
 * aceito); e o "levar" do colocar no lote a um piquete com situação à mão (Q1).
 *
 * O elenco: Lucas Vieira (produtor), "Fazenda Santa Clara" (SP); fornecedor "Leilão Vale Verde".
 * Dez garrotes de preços todos diferentes (2.310,00 + 47,00 x n), o lote "Recria" com todos.
 * Piquetes: Açude (30 dias de descanso), Grota (20), Cerrado (40) e Brejo (15, nunca usado).
 * O "hoje" anda com o `hoje()`, que entra de novo: a sessão em cookie vence com o tempo.
 *
 * | Passo | O que prova |
 * |---|---|
 * | pb.1 | o movimento errado (6 no Cerrado, 4 na Grota) é desfeito de uma vez: todos voltam sem piquete, o movimento fica desfeito e os piquetes errados não começam a descansar |
 * | pb.2 | o movimento certo: 6 no Açude, 4 na Grota |
 * | pb.3 | a venda de 2 da Grota: saem do piquete sozinhos, sem movimento |
 * | pb.4 | a venda dos outros 2: a Grota começa a descansar na data da venda; com ela arquivada, a correção da venda é recusada até reativar (Q2) |
 * | pb.5 | a correção devolve 1: ele volta à Grota, que volta a "Em uso" |
 * | pb.6 | arquivar a Grota com animal dentro é recusado; excluir o Açude (já recebeu gado) também |
 * | pb.7 | excluir o Brejo, que nunca teve gado |
 * | pb.8 | o incêndio no Cerrado: fica no histórico e a situação não muda |
 * | pb.9 | o desfazer do movimento certo é recusado depois da venda |
 * | pb.10 | a origem arquivada depois de um movimento: o desfazer recusado, o piquete reativado, o desfazer aceito |
 * | pb.11 | Q1: colocar no lote levando a um piquete com situação à mão: entra sem pedir a abertura e a situação fica |
 */
class JPbDesfazerManejoTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const EMAIL = 'lucas@santaclara.test';

    private function hoje(string $momento): void
    {
        Carbon::setTestNow($momento);
        $this->entrar(self::EMAIL);
    }

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private function piquete(int $id): array
    {
        return $this->ler("/api/piquetes/{$id}")->assertOk()->json('piquete');
    }

    /** @return list<int> */
    private function ids(string $coluna, mixed $valor): array
    {
        return DB::table('animais')->where($coluna, $valor)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function recusa($resposta, string $frase): void
    {
        $resposta->assertStatus(422);
        $this->assertSame($frase, $resposta->json('mensagem'));
    }

    public function test_jpb_desfazer_o_manejo_do_banco_vazio(): void
    {
        Carbon::setTestNow('2026-11-01 08:00:00');
        $this->assertSame(0, DB::table('usuarios')->count());
        $this->assertSame(0, DB::table('piquetes')->count());
        $this->elencoDoProdutor('Lucas Vieira', self::EMAIL, 'Fazenda Santa Clara', 'SP', '12345678909');

        // ---- pb.0 o elenco: fornecedor, 10 garrotes, o lote e quatro piquetes ---------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Leilão Vale Verde', 'chave_idempotencia' => 'forn-1'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], 'pb.0 o fornecedor');
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        $precos = array_map(fn (int $n) => number_format(2310 + 47 * $n, 2, '.', ''), range(0, 9));
        $grupos = array_map(fn (string $p) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $p], $precos);
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-11-01 08:00:00', 'chave_idempotencia' => 'compra-10', 'grupos' => $grupos,
        ])->assertCreated())
            ->exatamente(['animais' => 10, 'compra_itens' => 10, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], 'pb.0 a compra dos 10 garrotes');
        $a = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Recria', 'animal_ids' => $a, 'chave_idempotencia' => 'lote-criar'])->assertCreated())
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], 'pb.0 o lote');
        $lote = (int) DB::table('lotes')->value('id');

        $ids = [];
        foreach ([['Açude', 30], ['Grota', 20], ['Cerrado', 40], ['Brejo', 15]] as [$nome, $descanso]) {
            Efeitos::de(fn () => $this->acao('/api/piquetes', ['nome' => $nome, 'dias_descanso' => $descanso, 'chave_idempotencia' => "piquete-{$nome}"])->assertCreated())
                ->exatamente(['piquete_historico' => 1, 'piquetes' => 1], ['piquete_cadastrado'], "pb.0 o piquete {$nome}");
            $ids[$nome] = (int) DB::table('piquetes')->where('nome', $nome)->value('id');
        }
        ['Açude' => $acude, 'Grota' => $grota, 'Cerrado' => $cerrado, 'Brejo' => $brejo] = $ids;
        $selecaoLote = ['tipo' => 'lote', 'lote_id' => $lote];

        // ---- pb.1 o movimento errado, dividido, e o desfazer de uma vez -----------------------------
        $this->hoje('2026-11-02 09:00:00');
        $errado = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-11-02', 'chave_idempotencia' => 'mov-errado', 'selecao' => $selecaoLote,
            'destinos' => [['piquete_id' => $cerrado, 'quantidade' => 6], ['piquete_id' => $grota]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 10, 'movimento_pastagem_destinos' => 2, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pb.1 o movimento errado, dividido')
            ->retorno->json('movimento');
        $this->assertSame([6, 4], array_column($errado['destinos'], 'quantidade'));
        $this->assertTrue($errado['pode_desfazer']);
        $this->assertSame('em_uso', $this->piquete($cerrado)['situacao']['codigo']);
        $this->assertSame('em_uso', $this->piquete($grota)['situacao']['codigo']);

        $desfeito = Efeitos::de(fn () => $this->acao("/api/pastagem/movimentos/{$errado['id']}/desfazer", ['chave_idempotencia' => 'desfaz-errado'])
            ->assertOk()->assertJsonPath('reenvio_detectado', false))
            ->exatamente([], ['movimento_pastagem_desfeito'], 'pb.1 desfazer o movimento errado')
            ->retorno->json('movimento');
        $this->assertNotNull($desfeito['desfeito']);
        $this->assertFalse($desfeito['pode_desfazer']);
        $this->assertSame(10, DB::table('animais')->whereNull('piquete_id')->count(), 'todos voltaram para onde estavam, de uma vez');
        $this->assertNotNull(DB::table('movimentos_pastagem')->where('id', $errado['id'])->value('desfeito_em'));
        foreach ([$cerrado, $grota] as $errado_) {
            $p = $this->piquete($errado_);
            $this->assertSame(['disponivel', null, null], [$p['situacao']['codigo'], $p['situacao']['desde'], $p['situacao']['dias']], 'o piquete errado não começou a descansar');
            $this->assertSame(0, $p['ocupacao']['cabecas_adultas'] ?? 0);
        }
        // O movimento desfeito continua no histórico.
        $this->assertTrue($this->ler('/api/pastagem/movimentos')->json('movimentos.0.desfeito') !== null);
        Efeitos::de(fn () => $this->acao("/api/pastagem/movimentos/{$errado['id']}/desfazer", ['chave_idempotencia' => 'desfaz-errado'])->assertOk()->assertJsonPath('reenvio_detectado', true))
            ->nadaNovo('pb.1 reenvio do desfazer');
        Efeitos::de(fn () => $this->recusa($this->acao("/api/pastagem/movimentos/{$errado['id']}/desfazer", ['chave_idempotencia' => 'desfaz-outra']), 'Este movimento já foi desfeito.'))
            ->nadaNovo('pb.1 desfazer de novo, com outra chave');

        // ---- pb.2 o movimento certo: 6 no Açude e 4 na Grota -------------------------------------------
        $this->hoje('2026-11-03 09:00:00');
        $certo = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-11-03', 'chave_idempotencia' => 'mov-certo', 'selecao' => $selecaoLote,
            'destinos' => [['piquete_id' => $acude, 'quantidade' => 6], ['piquete_id' => $grota]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 10, 'movimento_pastagem_destinos' => 2, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pb.2 o movimento certo')
            ->retorno->json('movimento');
        $this->assertSame(array_slice($a, 0, 6), $this->ids('piquete_id', $acude));
        $daGrota = array_slice($a, 6); // 4 animais
        $this->assertSame($daGrota, $this->ids('piquete_id', $grota));
        // Os destinos são de primeira entrada: o desfazer do movimento errado não deixou descanso para trás.
        $this->assertSame(['primeira_entrada', 'primeira_entrada'], array_column($certo['destinos'], 'descanso'));

        // ---- pb.3 a venda de 2 da Grota: saem do piquete sozinhos ------------------------------------------
        $this->hoje('2026-11-05 10:00:00');
        $avista = ['forma_pagamento_liquidada', 'venda_concluida'];
        $venda = fn (int $animais) => ['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => $animais, 'vendas' => 1];
        Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => [$daGrota[0], $daGrota[1]], 'valor_bruto' => 5400.00, 'data_venda' => '2026-11-05 10:00:00', 'chave_idempotencia' => 'venda-1'])->assertCreated())
            ->exatamente($venda(2), $avista, 'pb.3 a venda de 2 animais da Grota');
        $g = $this->piquete($grota);
        $this->assertSame(2, $g['ocupacao']['por_categoria']['jovem'], 'saíram sozinhos: ficaram 2');
        $this->assertSame(['em_uso', '2026-11-03'], [$g['situacao']['codigo'], $g['situacao']['desde']]);
        $this->assertCount(2, $g['animais']);
        $this->assertSame(1, DB::table('movimentos_pastagem')->where('desfeito_em', null)->count(), 'a venda não grava movimento');
        $this->assertTrue(collect($g['historico'])->contains(fn ($h) => $h['tipo'] === 'saida_da_fazenda' && $h['quantidade'] === 2 && $h['motivo'] === 'vendido'));

        // ---- pb.4 a venda dos outros 2: a Grota começa a descansar na data da venda -----------------------------
        $this->hoje('2026-11-06 10:00:00');
        Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => [$daGrota[2], $daGrota[3]], 'valor_bruto' => 5100.00, 'data_venda' => '2026-11-06 10:00:00', 'chave_idempotencia' => 'venda-2'])->assertCreated())
            ->exatamente($venda(2), $avista, 'pb.4 a venda do resto da Grota');
        $venda2 = (int) DB::table('vendas')->where('chave_idempotencia', 'venda-2')->value('id');
        $g = $this->piquete($grota);
        $this->assertSame(['em_descanso', '2026-11-06', 0, 20], [$g['situacao']['codigo'], $g['situacao']['desde'], $g['situacao']['dias'], $g['situacao']['prazo']], 'o descanso conta da data da venda');
        $this->assertSame([], $g['animais']);

        // Q2 (DAp13): com a Grota vazia e arquivada, a correção que devolve um animal é recusada até reativar.
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$grota}/arquivar", ['chave_idempotencia' => 'arquiva-grota'])->assertOk())
            ->exatamente(['piquete_historico' => 1], ['piquete_arquivado'], 'pb.4 arquivar a Grota vazia');
        $this->hoje('2026-11-07 10:00:00');
        $corrigir = fn (string $chave) => $this->acao("/api/vendas/{$venda2}/corrigir", ['novos_animal_ids' => [$daGrota[2]], 'novo_valor_bruto' => 2500.00, 'chave_idempotencia' => $chave]);
        Efeitos::de(fn () => $this->recusa($corrigir('corrige-1'), "O garrote nº {$daGrota[3]} volta para o piquete Grota, que está arquivado: reative o piquete Grota antes de corrigir a venda."))
            ->nadaNovo('pb.4 a correção com a Grota arquivada é recusada');
        $this->assertSame('vendido', DB::table('animais')->where('id', $daGrota[3])->value('status'));
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$grota}/reativar", ['chave_idempotencia' => 'reativa-grota'])->assertOk())
            ->exatamente(['piquete_historico' => 1], ['piquete_reativado'], 'pb.4 reativar a Grota');

        // ---- pb.5 a correção que devolve 1: ele volta à Grota, que volta a "Em uso" -------------------------------
        Efeitos::de(fn () => $corrigir('corrige-2')->assertOk())
            ->exatamente($venda(1), ['forma_pagamento_liquidada', 'venda_corrigida'], 'pb.5 a correção devolve um animal');
        $this->assertSame('ativo', DB::table('animais')->where('id', $daGrota[3])->value('status'));
        $this->assertSame($grota, (int) DB::table('animais')->where('id', $daGrota[3])->value('piquete_id'));
        $g = $this->piquete($grota);
        $this->assertSame('em_uso', $g['situacao']['codigo'], 'volta a "Em uso"');
        $this->assertSame([$daGrota[3]], array_column($g['animais'], 'id'));
        $this->assertSame(1, DB::table('movimentos_pastagem')->where('desfeito_em', null)->count(), 'a correção não grava movimento');

        // ---- pb.6 arquivar com animal dentro e excluir o que já recebeu gado: recusados ---------------------------
        Efeitos::de(fn () => $this->recusa($this->acao("/api/piquetes/{$grota}/arquivar", ['chave_idempotencia' => 'arquiva-recusado']), 'Tire os animais do piquete Grota antes de arquivar.'))
            ->nadaNovo('pb.6 arquivar a Grota com animal dentro');
        Efeitos::de(fn () => $this->recusa($this->acao("/api/piquetes/{$acude}/excluir", ['chave_idempotencia' => 'exclui-acude']), 'Este piquete já recebeu gado: arquive em vez de excluir.'))
            ->nadaNovo('pb.6 excluir o Açude, que já recebeu gado');

        // ---- pb.7 excluir o piquete que nunca teve gado -----------------------------------------------------------
        $this->assertTrue($this->piquete($brejo)['pode_excluir']);
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$brejo}/excluir", ['chave_idempotencia' => 'exclui-brejo'])->assertOk()->assertJsonPath('excluido', true))
            ->exatamente(['piquete_historico' => 1, 'piquetes' => -1], ['piquete_excluido'], 'pb.7 excluir o Brejo');
        $this->assertSame(['Açude', 'Cerrado', 'Grota'], array_column($this->ler('/api/piquetes')->json('piquetes'), 'nome'));
        $this->assertSame(0, DB::table('piquetes')->where('id', $brejo)->count());

        // ---- pb.8 o incêndio no Cerrado: fica no histórico e a situação não muda --------------------------------------
        $antes = $this->piquete($cerrado)['situacao'];
        Efeitos::de(fn () => $this->acao('/api/incendios', ['piquete_id' => $cerrado, 'data_incendio' => '2026-11-07', 'chave_idempotencia' => 'incendio-1'])->assertCreated())
            ->exatamente(['incendios' => 1], ['incendio_registrado'], 'pb.8 o incêndio no Cerrado');
        $cerradoLido = $this->piquete($cerrado);
        $this->assertSame($antes, $cerradoLido['situacao'], 'sem a escolha de "Queimado", a situação não muda');
        $this->assertSame('disponivel', $cerradoLido['situacao']['codigo']);
        $incendios = array_values(array_filter($cerradoLido['historico'], fn ($h) => $h['tipo'] === 'incendio'));
        $this->assertCount(1, $incendios);
        $this->assertSame('2026-11-07', $incendios[0]['data']);
        $this->assertSame('Lucas Vieira', $incendios[0]['usuario'], 'DA13: a linha do incêndio diz quem registrou');
        $this->assertSame('Este piquete já recebeu gado: arquive em vez de excluir.', $cerradoLido['motivo_nao_exclui'], 'o movimento desfeito também conta como gado recebido');

        // ---- pb.9 o desfazer do movimento certo, depois da venda: recusado -------------------------------------------
        Efeitos::de(fn () => $this->recusa($this->acao("/api/pastagem/movimentos/{$certo['id']}/desfazer", ['chave_idempotencia' => 'desfaz-certo']), "Este movimento não se desfaz: o garrote nº {$daGrota[0]} já saiu da fazenda."))
            ->nadaNovo('pb.9 desfazer depois da venda');
        $lido = collect($this->ler('/api/pastagem/movimentos')->json('movimentos'))->firstWhere('id', $certo['id']);
        $this->assertFalse($lido['pode_desfazer']);
        $this->assertSame("Este movimento não se desfaz: o garrote nº {$daGrota[0]} já saiu da fazenda.", $lido['motivo_nao_desfaz']);

        // ---- pb.10 a origem arquivada depois de um movimento (DAp13) ---------------------------------------------------
        $this->hoje('2026-11-10 09:00:00');
        $doAcude = $this->ids('piquete_id', $acude);
        $this->assertCount(6, $doAcude);
        $levar = Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-11-10', 'chave_idempotencia' => 'mov-acude-cerrado', 'selecao' => ['tipo' => 'animais', 'animal_ids' => $doAcude], 'destinos' => [['piquete_id' => $cerrado]],
        ])->assertCreated())
            ->exatamente(['movimento_pastagem_animais' => 6, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1], ['animais_movidos'], 'pb.10 do Açude para o Cerrado')
            ->retorno->json('movimento');
        $this->assertSame([['piquete_id' => $acude, 'nome' => 'Açude', 'quantidade' => 6]], $levar['origens']);
        $this->assertTrue($levar['pode_desfazer']);
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$acude}/arquivar", ['chave_idempotencia' => 'arquiva-acude'])->assertOk())
            ->exatamente(['piquete_historico' => 1], ['piquete_arquivado'], 'pb.10 arquivar o Açude vazio');
        $frase = 'Este movimento não se desfaz: o piquete Açude está arquivado. Reative o piquete Açude para desfazer.';
        Efeitos::de(fn () => $this->recusa($this->acao("/api/pastagem/movimentos/{$levar['id']}/desfazer", ['chave_idempotencia' => 'desfaz-acude']), $frase))
            ->nadaNovo('pb.10 o desfazer com a origem arquivada');
        $lido = collect($this->ler('/api/pastagem/movimentos')->json('movimentos'))->firstWhere('id', $levar['id']);
        $this->assertFalse($lido['pode_desfazer']);
        $this->assertSame($frase, $lido['motivo_nao_desfaz']);
        $this->assertSame(6, DB::table('animais')->where('piquete_id', $cerrado)->count(), 'nenhum animal ficou num piquete arquivado');
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$acude}/reativar", ['chave_idempotencia' => 'reativa-acude'])->assertOk())
            ->exatamente(['piquete_historico' => 1], ['piquete_reativado'], 'pb.10 reativar o Açude');
        Efeitos::de(fn () => $this->acao("/api/pastagem/movimentos/{$levar['id']}/desfazer", ['chave_idempotencia' => 'desfaz-acude-2'])->assertOk()->assertJsonPath('movimento.desfeito.usuario', 'Lucas Vieira'))
            ->exatamente([], ['movimento_pastagem_desfeito'], 'pb.10 o desfazer depois de reativar');
        $this->assertSame($doAcude, $this->ids('piquete_id', $acude), 'os 6 voltaram para o Açude');
        $this->assertSame(0, DB::table('animais')->where('piquete_id', $cerrado)->count());
        $this->assertSame('em_uso', $this->piquete($acude)['situacao']['codigo']);

        // ---- pb.11 Q1: o "levar" do colocar a um piquete do lote com situação à mão --------------------------------------
        // O Açude fica em reforma com o gado dentro (situação à mão); um animal solto entra no lote levando-o ao Açude.
        Efeitos::de(fn () => $this->acao("/api/piquetes/{$acude}/situacao", ['situacao' => 'reforma', 'data' => '2026-11-10', 'chave_idempotencia' => 'reforma-acude'])->assertOk())
            ->exatamente(['piquete_historico' => 1], ['piquete_situacao_alterada'], 'pb.11 o Açude em reforma, com o gado dentro');
        $solto = $daGrota[3];
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/tirar", ['animal_ids' => [$solto], 'chave_idempotencia' => 'tirar-solto'])->assertOk())
            ->exatamente(['lote_historico' => 1], ['lote_animais_retirados'], 'pb.11 o animal sai do lote (continua na Grota)');
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/colocar", ['animal_ids' => [$solto], 'levar_para_piquete_id' => $acude, 'chave_idempotencia' => 'colocar-levar'])->assertOk())
            ->exatamente(
                ['lote_historico' => 1, 'movimento_pastagem_animais' => 1, 'movimento_pastagem_destinos' => 1, 'movimentos_pastagem' => 1],
                ['lote_animais_colocados', 'animais_movidos'],
                'pb.11 colocar levando ao Açude em reforma'
            );
        $this->assertSame($acude, (int) DB::table('animais')->where('id', $solto)->value('piquete_id'));
        $reforma = $this->piquete($acude)['situacao'];
        $this->assertSame(['reforma', '2026-11-10'], [$reforma['codigo'], $reforma['desde']], 'a situação não mudou e ninguém pediu a abertura');
        $this->assertSame(0, DB::table('piquete_historico')->where('piquete_id', $acude)->where('tipo', 'reaberto')->count());
        $this->assertSame(7, count($this->piquete($acude)['animais']));
    }
}
