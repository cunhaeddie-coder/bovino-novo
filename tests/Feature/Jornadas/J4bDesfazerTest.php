<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J4b (DE20, DE21), desfazer na etapa 4, INTEIRA (a primeira parte veio na E4-A8.00 e o passo 7 na E4-A8.03, com o pacote 5 no ar): do banco vazio, com o começo da J4a de que precisa (o elenco, as duas fazendas
 * do CPF de Ana, o rebanho existente, o rufião, os piquetes Açude, Sede e Maternidade, o fornecedor), tudo pelas rotas. Sem conferir de novo os efeitos
 * do começo; cada desfazer confere TODAS as tabelas e os eventos exatos (`Efeitos`), o resultado de negócio e a Carteira. As recusas conferem a frase
 * exata da API e que nada mudou (`nadaNovo`). Valores diferentes em tudo (R3), menos a compra lançada em dobro, que é igual de propósito (é o dobro).
 *
 * Diferenças entre a DE20 e o código (o teste segue o código e diz aqui):
 *  - Passo 1: o dinheiro volta como uma obrigação a receber e uma forma já paga no dia da compra (03/12); o histórico do piquete mostra `saida_da_fazenda` com
 *    o motivo `desfeito`, no dia em que se desfaz (14/12), não no dia da compra.
 *  - Passo 2: a vacina grava 2 linhas em `desfazeres` (a do evento de saúde e a do consumo do insumo), por desenho do `DesfazerEventoSaudeService`.
 *  - Passo 4: "a vaca nº 26" é a vaca do rebanho existente; R$ 5.200,00 contra a parcela de R$ 4.400,00 deixa R$ 800,00 de diferença, paga na hora.
 *  - Passo 5: "3 bezerros" são 2 bezerros e a vaca em protocolo (o protocolo é de vaca, e a DE20 pede as etapas fechadas pela venda reabrindo).
 *  - Passo 6: a venda com parcela a prazo comum NÃO nasce pelas rotas (`POST /api/vendas` só cria venda à vista). A única venda com parcela a prazo nasce
 *    do pagamento de uma parcela com animal e a diferença "em aberto"; essa venda não se anula por outra regra, com a frase "... é o animal entregue
 *    em pagamento de ... e não se corrige nem se anula". O teste prova esse caminho (6.1 a 6.3) e deixa o caso da DE20 para quando a venda a prazo tiver rota.
 *  - Passo 7: a GTA precisa de bois ativos e livres, e os 5 garrotes do passo 1 já têm outro uso mais adiante: o teste compra 2 bois adultos (R$ 3.150,00 e
 *    R$ 3.260,00; a compra fica de pé e entra no saldo do fim). A "segunda tentativa de desfazer" é o desfazer da conclusão pedido de novo (outra chave) depois
 *    de a GTA ser cancelada: a API recusa com a frase do "já foi desfeita uma vez" (o desfazer da conclusão vale uma vez, GT1).
 *  - Passo 9: o desfazer do exame, do cio, do protocolo e do leite é o da DE21; o cio que o exame usa segura o desfazer (QD2).
 *
 * Passo da DE20 (a frase) -> passo do teste e asserção:
 *
 * | Passo | Frase | Passo no teste | Asserção |
 * |---|---|---|---|
 * | 1 | A compra lançada em dobro, levada ao Açude por um Mover, se desfaz: os animais `desfeito`, o dinheiro volta como recebido em 03/12, o histórico do piquete mostra a saída | 1.0 a 1.4 | +1 desfazer, +1 obrigação, +1 forma; `compra_desfeita`; animais `desfeito`; a volta recebida em 03/12; Carteira com a entrada de 14.250,00; `saida_da_fazenda` no piquete; reenvio e segundo desfazer recusado |
 * | 2 | A compra com um animal vacinado é recusada; a vacina se desfaz (as doses voltam) e então a compra se desfaz | 2.1 a 2.8 | a frase "Desfaça a vacina antes."; +2 desfazeres; 30 -> 50 doses; a compra se desfaz |
 * | 2 (DE21) | A compra com uma novilha de cio marcado é recusada; desfaz-se a marcação, e a compra se desfaz | 2.6 a 2.8 | a frase "Desfaça a marcação do cio antes."; `marcacao_cio_desfeita`; a compra se desfaz |
 * | 3 | A parcela paga em 05/12 tem o pagamento desfeito (o lançamento contrário em 05/12); paga de novo em 07/12 lança com `:pagamento-2`; a Carteira fecha certa | 3.1 a 3.4 | `forma_pagamento_desfeita`; a chave `:desfeito` em 05/12; a chave `:pagamento-2` em 07/12; o saldo da parcela é uma saída só |
 * | 4 | O pagamento com a vaca se desfaz: a parcela pendente, a vaca no piquete Sede, a venda desfeita, a diferença desfeita e cancelada | 4.1, 4.2 | +4 desfazeres; 3 x `forma_pagamento_desfeita` e `venda_desfeita`; a vaca `ativo` no Sede; `desfeita` na venda; `cancelada_em` na diferença |
 * | 5 | A venda é anulada: a versão com zero e R$ 0,00, os animais de volta, a Carteira com o contrário na data da venda, as etapas do protocolo reabrem | 5.1 a 5.4 | `venda_anulada`; a versão com `anulacao`; os animais ativos e os bezerros na Maternidade; `nao_feita_em` nulo; a chave `venda-anulada-N` em 10/12; reenvio e segunda anulação |
 * | 6 | A venda com parcela a prazo recebida não se anula | 6.1 a 6.3 | ver a diferença acima |
 * | 7 | A GTA concluída tem a conclusão desfeita (a venda anulada, a GTA emitida) e é cancelada com o motivo; a segunda tentativa de desfazer é recusada | 7.0 a 7.6 | `gtas` +1 e `gta_emitida`; `gta_concluida` com a venda de R$ 9.100,00; +1 desfazer, `venda_anulada` e `gta_conclusao_desfeita`; a GTA `emitida` sem venda, os 2 bois `ativo`; o lançamento contrário em 09/12/2026; reenvio sem rastro; `gta_cancelada` com o motivo; a frase "Não dá para desfazer de novo ..." |
 * | 8 | A morte (engano) se desfaz; a transferência se desfaz (os do destino `desfeito`, os da origem ativos, a do lote de volta ao lote); desfazer de novo é recusado; com pesagem no destino, é recusado | 8.1 a 8.7 | `morte_desfeita`; `transferencia_desfeita` x2 e `lote_animais_voltaram`; os status; o lote; as frases das recusas |
 * | 9 | Desfazem-se a troca, o nascimento, a desmama (o custo volta a 0 e a categoria a bezerro), a mudança de categoria, a pesagem, o uso do estoque e a divisão do lote | 9.1 a 9.7 | um evento `..._desfeita` e +1 desfazer em cada; o custo 0,00 e a categoria; as 8 doses voltam; o garrote volta ao lote |
 * | 9 (DE21) | Desfazem-se o exame, o protocolo e o lançamento do leite | 9.8 a 9.10 | o cio que o exame usa segura o desfazer do cio; `confirmacao_prenhez_desfeita`, `protocolo_reprodutivo_desfeito`, `producao_leiteira_desfeita`; o protocolo desfeito recusa etapa; a lista mantém o exame `desfeita` |
 * | 10 | A vacina com data antes da chegada é recusada (FD2); o fato com data depois da saída, com a da DP3 | 10.1, 10.2 | as duas frases; nada novo |
 * | 11 | O desfazer do contrato de João Pereira com a 1ª parcela paga é recusado; o pagamento se desfaz e então o contrato; desfazer de novo é recusado | 11.1 a 11.5 | a frase "Desfaça esse pagamento antes."; `arrendamento_desfeito`; as 24 parcelas canceladas e fora das Pendentes |
 * | 12 | O contrato de Maria Souza é encerrado num dia do mês passado; uma parcela paga antes segura o encerramento; o encerramento se desfaz, as parcelas voltam, uma se paga | 12.1 a 12.6 | `arrendamento_encerrado`; as 12 parcelas canceladas; `encerramento_arrendamento_desfeito`; as 12 de volta nas Pendentes |
 * | todos | A Carteira fecha: cada desfazer tem o lançamento contrário | 13 | 29 lançamentos sem chave repetida; saldo -21.160,00 = recebido - pago em Pagos e recebidos |
 */
class J4bDesfazerTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const ANA = 'ana.ribeiro@boaesperanca.test';

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /** @return list<int> */
    private function ids(string $tabela, array $onde = []): array
    {
        return DB::table($tabela)->where($onde)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_j4b_desfazer_do_banco_vazio(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');

        // ---- 0 o banco está vazio e o começo da J4a: o elenco, o rebanho existente, os piquetes ------------
        foreach (['usuarios', 'fazendas', 'animais', 'fornecedores', 'compras', 'lotes', 'vendas', 'eventos_dominio', 'contas', 'lancamentos', 'desfazeres', 'arrendamentos'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }
        $this->elencoDoProdutor('Ana Ribeiro', self::ANA, 'Fazenda Boa Esperança', 'MS', '39053344705', 'feminino');
        $boa = $this->fazendaId;
        $this->chamar('POST', '/api/fazendas', ['nome' => 'Fazenda Santa Luzia', 'estado' => 'MS', 'documento' => '39053344705', 'chave_idempotencia' => 'j4b-santa-luzia'])->assertCreated();
        $luzia = (int) DB::table('fazendas')->where('nome', 'Fazenda Santa Luzia')->value('id');
        $this->chamar('PUT', '/api/configuracoes/desmama', ['fazenda_id' => $boa, 'valor_macho' => 1950.00, 'valor_femea' => 1780.00, 'chave_idempotencia' => 'j4b-desmama-valor'])->assertOk();
        $this->acao('/api/fornecedores', ['nome' => 'Agropecuária Vale Verde', 'documento' => '11222333000181', 'chave_idempotencia' => 'j4b-forn'])->assertCreated();
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        foreach (['Piquete do Açude', 'Piquete Sede', 'Piquete Maternidade'] as $k => $nome) {
            $this->acao('/api/piquetes', ['nome' => $nome, 'dias_descanso' => 30 + $k, 'chave_idempotencia' => "j4b-piq-{$k}"])->assertCreated();
        }
        [$acude, $sede, $maternidade] = $this->ids('piquetes');
        $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-01', 'chave_idempotencia' => 'j4b-rebanho',
            'grupos' => [
                ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4300.00'],
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '6100.00'],
            ],
        ])->assertCreated();
        [$vacaA, $vacaB, $vacaC, $rufiao] = $this->ids('animais');
        $this->acao("/api/animais/{$rufiao}/funcao-reprodutiva", ['funcao' => 'rufiao', 'chave_idempotencia' => 'j4b-rufiao'])->assertOk();

        // ---- 1 a compra lançada em dobro, levada ao Açude, se desfaz --------------------------------------------
        $precos = ['2700.00', '2800.00', '2850.00', '2900.00', '3000.00'];
        $grupos = array_map(fn ($p) => ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $p], $precos);
        $this->acao('/api/compras', ['fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-03 09:00:00', 'chave_idempotencia' => 'j4b-compra-1', 'grupos' => $grupos])->assertCreated();
        $dobro = Efeitos::de(fn () => $this->acao('/api/compras', ['fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-03 09:05:00', 'chave_idempotencia' => 'j4b-compra-dobro', 'grupos' => $grupos])->assertCreated());
        $dobro->exatamente(['animais' => 5, 'compra_itens' => 5, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], '1.0 a compra lançada em dobro');
        [$compra1, $compraDobro] = $this->ids('compras');
        $garrotes1 = DB::table('compra_itens')->where('compra_id', $compra1)->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        $garrotesDobro = DB::table('compra_itens')->where('compra_id', $compraDobro)->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-12-04', 'chave_idempotencia' => 'j4b-mover-dobro', 'selecao' => ['tipo' => 'animais', 'animal_ids' => $garrotesDobro], 'destinos' => [['piquete_id' => $acude]],
        ])->assertCreated())->exatamente(['movimentos_pastagem' => 1, 'movimento_pastagem_destinos' => 1, 'movimento_pastagem_animais' => 5], ['animais_movidos'], '1.1 os animais do dobro no Açude');
        $this->processarTodosOsEventos();
        $desfeita = Efeitos::de(fn () => $this->acao("/api/compras/{$compraDobro}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-dobro'])->assertCreated());
        $desfeita->exatamente(['desfazeres' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_desfeita'], '1.2 o desfazer da compra em dobro');
        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $garrotesDobro)->pluck('status')->unique()->values()->all());
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', $garrotes1)->pluck('status')->unique()->values()->all(), 'a compra de verdade fica');
        $volta = DB::table('obrigacoes_financeiras')->orderByDesc('id')->first();
        $this->assertSame(['a_receber', '14250.00'], [$volta->direcao, $this->d($volta->valor)]);
        $formaVolta = DB::table('formas_pagamento')->orderByDesc('id')->first();
        $this->assertSame('2026-12-03', substr((string) $formaVolta->pago_em, 0, 10), 'o dinheiro volta como recebido no dia da compra');
        $this->processarTodosOsEventos();
        $lanc = DB::table('lancamentos')->orderBy('id')->get();
        $this->assertSame(['saida', 'saida', 'entrada'], $lanc->pluck('tipo')->all());
        $this->assertSame('0.00', $this->d($lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor) + 14250.00), 'a Carteira: -14.250,00 -14.250,00 +14.250,00');
        $historicoAcude = collect($this->ler("/api/piquetes/{$acude}")->assertOk()->json('piquete.historico'));
        $saida = $historicoAcude->firstWhere('tipo', 'saida_da_fazenda');
        $this->assertSame([5, 'desfeito', '2026-12-14'], [$saida['quantidade'], $saida['motivo'], $saida['data']], 'o histórico do piquete mostra a saída');
        $this->assertSame(5, $historicoAcude->firstWhere('tipo', 'entrada')['quantidade']);
        $this->assertSame(0, DB::table('animais')->where('piquete_id', $acude)->where('status', 'ativo')->count());
        Efeitos::de(fn () => $this->acao("/api/compras/{$compraDobro}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-dobro'])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('1.3 reenvio do desfazer');
        $outra = Efeitos::de(fn () => $this->acao("/api/compras/{$compraDobro}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-dobro-2'])->assertStatus(422));
        $outra->nadaNovo('1.4 desfazer a compra já desfeita, com outra chave');
        $this->assertSame('Esta compra já foi desfeita em 14/12/2026.', $outra->retorno->json('mensagem'));

        // ---- 2 a compra com um animal vacinado e uma novilha de cio marcado ---------------------------------------
        Efeitos::de(fn () => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-04 10:00:00', 'chave_idempotencia' => 'j4b-vacina',
            'itens' => [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 50, 'valor_unitario' => 6.40]],
        ])->assertCreated())->exatamente(['compra_insumo_itens' => 1, 'compras_insumo' => 1, 'formas_pagamento' => 1, 'insumos' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_insumo_concluida'], '2.0 a compra da vacina');
        $vacina = (int) DB::table('insumos')->value('id');
        $compraC = Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-05 08:00:00', 'chave_idempotencia' => 'j4b-compra-c',
            'grupos' => [
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2610.00'],
                ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2470.00'],
            ],
        ])->assertCreated());
        $compraC->exatamente(['animais' => 2, 'compra_itens' => 2, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], '2.1 a compra do garrote e da novilha');
        $idCompraC = (int) DB::table('compras')->where('chave_idempotencia', 'j4b-compra-c')->value('id');
        [$garroteC, $novilhaC] = DB::table('compra_itens')->where('compra_id', $idCompraC)->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$garroteC], 'insumo_id' => $vacina, 'quantidade' => 20, 'descricao' => 'Vacinação contra aftosa', 'data_aplicacao' => '2026-12-06 08:00:00', 'chave_idempotencia' => 'j4b-saude',
        ])->assertCreated())->exatamente(['consumos_insumo' => 1, 'eventos_saude' => 1], ['consumo_insumo_registrado', 'evento_saude_registrado'], '2.2 o garrote vacinado');
        $eventoSaude = (int) DB::table('eventos_saude')->value('id');
        $this->assertEquals(30, DB::table('insumos')->where('id', $vacina)->value('quantidade'));
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', [
            'vaca_id' => $novilhaC, 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-12-07 06:30:00', 'chave_idempotencia' => 'j4b-cio',
        ])->assertCreated())->exatamente(['marcacoes_cio' => 1], ['marcacao_cio_registrada'], '2.3 o cio da novilha');
        $cio = (int) DB::table('marcacoes_cio')->value('id');
        // O desfazer da compra, preso pela vacina: a frase do desenho 1, sem efeito.
        $presa = Efeitos::de(fn () => $this->acao("/api/compras/{$idCompraC}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-c-1'])->assertStatus(422));
        $presa->nadaNovo('2.4 a compra com animal vacinado não se desfaz');
        $this->assertSame('Não dá para desfazer: o garrote nº 15 tomou Vacinação contra aftosa em 06/12/2026. Desfaça a vacina antes.', $presa->retorno->json('mensagem'));
        // A vacina se desfaz: as 20 doses voltam.
        Efeitos::de(fn () => $this->acao("/api/eventos-saude/{$eventoSaude}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-saude'])->assertCreated())
            ->exatamente(['desfazeres' => 2], ['evento_saude_desfeito'], '2.5 desfazer a vacina');
        $this->assertEquals(50, DB::table('insumos')->where('id', $vacina)->value('quantidade'), 'as 20 doses voltam');
        // Agora o cio segura a compra.
        $presaCio = Efeitos::de(fn () => $this->acao("/api/compras/{$idCompraC}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-c-2'])->assertStatus(422));
        $presaCio->nadaNovo('2.6 a compra com a novilha de cio marcado não se desfaz');
        $this->assertSame('Não dá para desfazer: a novilha nº 16 teve cio marcado em 07/12/2026. Desfaça a marcação do cio antes.', $presaCio->retorno->json('mensagem'));
        Efeitos::de(fn () => $this->acao("/api/marcacoes-cio/{$cio}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-cio'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['marcacao_cio_desfeita'], '2.7 desfazer a marcação do cio');
        Efeitos::de(fn () => $this->acao("/api/compras/{$idCompraC}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-c-3'])->assertCreated())
            ->exatamente(['desfazeres' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_desfeita'], '2.8 a compra se desfaz');
        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', [$garroteC, $novilhaC])->pluck('status')->unique()->values()->all());

        // ---- 3 a parcela paga em 05/12 tem o pagamento desfeito; paga de novo em 07/12 ------------------------------
        $this->acao('/api/fornecedores', ['nome' => 'João Pereira', 'chave_idempotencia' => 'j4b-forn-joao'])->assertCreated();
        $joao = (int) DB::table('fornecedores')->where('nome', 'João Pereira')->value('id');
        Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $joao, 'valor_parcela' => 2250.00, 'periodicidade' => 'mensal', 'data_inicio' => '2026-01-01', 'data_fim' => '2027-12-31',
            'primeiro_vencimento' => '2026-01-10', 'chave_idempotencia' => 'j4b-arrend-joao',
        ])->assertCreated())->exatamente(['arrendamentos' => 1, 'formas_pagamento' => 24, 'obrigacoes_financeiras' => 24, 'parcelas_arrendamento' => 24], ['arrendamento_registrado'], '3.0 o arrendamento de João Pereira');
        $arrJoao = (int) DB::table('arrendamentos')->where('fornecedor_id', $joao)->value('id');
        $parcelasJoao = DB::table('parcelas_arrendamento')->where('arrendamento_id', $arrJoao)->orderBy('numero_parcela')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $formaDaParcela = fn (int $k): int => (int) DB::table('formas_pagamento')
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->where('obrigacoes_financeiras.parcela_arrendamento_id', $parcelasJoao[$k - 1])->value('formas_pagamento.id');
        $forma2 = $formaDaParcela(2);
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$forma2}/liquidar", ['pago_em' => '2026-12-05'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '3.1 a parcela 2 paga em 05/12');
        $this->processarTodosOsEventos();
        $desfazPagamento = Efeitos::de(fn () => $this->acao("/api/formas-pagamento/{$forma2}/desfazer-pagamento", ['chave_idempotencia' => 'j4b-desfaz-pagamento'])->assertCreated());
        $desfazPagamento->exatamente(['desfazeres' => 1], ['forma_pagamento_desfeita'], '3.2 desfazer o pagamento');
        $this->assertNull(DB::table('formas_pagamento')->where('id', $forma2)->value('pago_em'), 'a parcela volta a pendente');
        $this->processarTodosOsEventos();
        $contrario = DB::table('lancamentos')->where('chave_idempotencia', "forma-pagamento-{$forma2}:desfeito")->sole();
        $this->assertSame(['entrada', '2250.00', '2026-12-05'], [$contrario->tipo, $this->d($contrario->valor), substr($contrario->data_lancamento, 0, 10)], 'o lançamento contrário, no dia do pagamento');
        Efeitos::de(fn () => $this->acao("/api/formas-pagamento/{$forma2}/desfazer-pagamento", ['chave_idempotencia' => 'j4b-desfaz-pagamento'])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('3.3 reenvio do desfazer do pagamento');
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$forma2}/liquidar", ['pago_em' => '2026-12-07'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '3.4 paga de novo em 07/12');
        $this->processarTodosOsEventos();
        $segundo = DB::table('lancamentos')->where('chave_idempotencia', "forma-pagamento-{$forma2}:pagamento-2")->sole();
        $this->assertSame(['saida', '2250.00', '2026-12-07'], [$segundo->tipo, $this->d($segundo->valor), substr($segundo->data_lancamento, 0, 10)], 'o segundo pagamento lança com a chave :pagamento-2');
        $saldoDaParcela = DB::table('lancamentos')->whereIn('chave_idempotencia', ["forma-pagamento-{$forma2}", "forma-pagamento-{$forma2}:desfeito", "forma-pagamento-{$forma2}:pagamento-2"])->get()
            ->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
        $this->assertSame('-2250.00', $this->d($saldoDaParcela), 'a Carteira fecha certa: pagou, voltou, pagou de novo = uma saída só');

        // ---- 4 o pagamento com a vaca (R$ 5.200,00, mais R$ 800,00 de diferença) se desfaz ----------------------------
        $this->acao('/api/fornecedores', ['nome' => 'Eduardo Lima', 'chave_idempotencia' => 'j4b-forn-eduardo'])->assertCreated();
        $eduardo = (int) DB::table('fornecedores')->where('nome', 'Eduardo Lima')->value('id');
        $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $eduardo, 'valor_parcela' => 4400.00, 'periodicidade' => 'mensal', 'data_inicio' => '2026-02-01', 'data_fim' => '2027-01-31',
            'primeiro_vencimento' => '2026-02-05', 'chave_idempotencia' => 'j4b-arrend-eduardo',
        ])->assertCreated();
        $arrEduardo = (int) DB::table('arrendamentos')->where('fornecedor_id', $eduardo)->value('id');
        $parcelaEduardo = (int) DB::table('formas_pagamento')->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrEduardo)->where('parcelas_arrendamento.numero_parcela', 1)->value('formas_pagamento.id');
        $this->acao('/api/pastagem/movimentos', ['data' => '2026-12-01', 'chave_idempotencia' => 'j4b-mover-vaca', 'selecao' => ['tipo' => 'animais', 'animal_ids' => [$vacaA]], 'destinos' => [['piquete_id' => $sede]]])->assertCreated();
        $pagoComVaca = Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$parcelaEduardo}/liquidar", [
            'meio' => 'especie', 'animal_id' => $vacaA, 'valor_animal' => 5200.00, 'acerto_diferenca' => 'dinheiro', 'pago_em' => '2026-12-09',
        ])->assertOk());
        $pagoComVaca->exatamente(['formas_pagamento' => 2, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1], ['forma_pagamento_liquidada', 'forma_pagamento_liquidada', 'venda_concluida', 'forma_pagamento_liquidada'], '4.1 pagar a parcela com a vaca');
        $this->assertSame('vendido', DB::table('animais')->where('id', $vacaA)->value('status'));
        $vendaDaVaca = (int) DB::table('vendas')->value('id');
        $this->assertSame('5200.00', $this->d(DB::table('vendas')->where('id', $vendaDaVaca)->value('valor_bruto')));
        $diferenca = DB::table('formas_pagamento')->where('diferenca_de_forma_pagamento_id', $parcelaEduardo)->first();
        $this->assertSame(['800.00', '4400.00', '5200.00'], [$this->d($diferenca->valor), $this->d(DB::table('formas_pagamento')->where('id', $parcelaEduardo)->value('valor_liquidado_reais')), $this->d(DB::table('formas_pagamento')->where('id', $parcelaEduardo)->value('valor_troca'))]);
        $desfeitoComVaca = Efeitos::de(fn () => $this->acao("/api/formas-pagamento/{$parcelaEduardo}/desfazer-pagamento", ['chave_idempotencia' => 'j4b-desfaz-vaca'])->assertCreated());
        $desfeitoComVaca->exatamente(['desfazeres' => 4], ['forma_pagamento_desfeita', 'forma_pagamento_desfeita', 'forma_pagamento_desfeita', 'venda_desfeita'], '4.2 desfazer o pagamento com a vaca');
        $this->assertNull(DB::table('formas_pagamento')->where('id', $parcelaEduardo)->value('pago_em'), 'a parcela volta a pendente');
        $this->assertSame(['ativo', $sede], [DB::table('animais')->where('id', $vacaA)->value('status'), (int) DB::table('animais')->where('id', $vacaA)->value('piquete_id')], 'a vaca volta ao piquete Sede');
        $vendaLida = collect($this->ler('/api/vendas')->assertOk()->json('vendas'))->firstWhere('id', $vendaDaVaca);
        $this->assertSame('Ana Ribeiro', $vendaLida['desfeita']['por'], 'a venda dela fica desfeita');
        $this->assertSame('2026-12-14', $vendaLida['desfeita']['em']);
        $this->assertNotNull(DB::table('formas_pagamento')->where('id', $diferenca->id)->value('cancelada_em'), 'a diferença fica cancelada');
        $this->processarTodosOsEventos();

        // ---- 5 a venda de 3 animais (2 bezerros e uma vaca em protocolo) é anulada ---------------------------------
        $this->acao('/api/nascimentos', ['modo' => 'varios', 'data' => '2026-12-06', 'machos' => 1, 'femeas' => 1, 'raca' => 'Nelore', 'piquete_id' => $maternidade, 'chave_idempotencia' => 'j4b-nasc'])->assertCreated();
        $bezerros = DB::table('animais')->where('tipo_origem', 'nascido_na_fazenda')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertCount(2, $bezerros);
        $this->acao('/api/protocolos-reprodutivos', ['animal_ids' => [$vacaB], 'data_inicio' => '2026-12-08', 'chave_idempotencia' => 'j4b-protocolo-venda'])->assertCreated();
        $protocoloVenda = (int) DB::table('protocolos_reprodutivos')->where('chave_idempotencia', 'j4b-protocolo-venda')->value('id');
        $vendidos = [...$bezerros, $vacaB];
        Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => $vendidos, 'valor_bruto' => 7350.00, 'data_venda' => '2026-12-10 10:00:00', 'chave_idempotencia' => 'j4b-venda'])->assertCreated())
            ->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 3, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida'], '5.1 a venda dos 3 animais');
        $vendaOriginal = (int) DB::table('vendas')->where('chave_idempotencia', 'j4b-venda')->value('id');
        $this->assertSame([2, 3], [DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloVenda)->whereNotNull('nao_feita_em')->count(), DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloVenda)->count()], 'a venda fecha as etapas que faltavam');
        $this->processarTodosOsEventos();
        $anulacao = Efeitos::de(fn () => $this->acao("/api/vendas/{$vendaOriginal}/anular", ['chave_idempotencia' => 'j4b-anular'])->assertCreated());
        $anulacao->exatamente(['lancamentos_fiscais' => 1, 'vendas' => 1], ['venda_anulada'], '5.2 anular a venda');
        $versao = DB::table('vendas')->orderByDesc('id')->first();
        $this->assertSame([$vendaOriginal, 1, '0.00'], [(int) $versao->venda_original_id, (int) $versao->anulacao, $this->d($versao->valor_bruto)], 'a versão com zero animais e R$ 0,00');
        $this->assertSame(0, DB::table('venda_animal')->where('venda_id', $versao->id)->count());
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', $vendidos)->pluck('status')->unique()->values()->all());
        $this->assertSame([$maternidade, $maternidade], DB::table('animais')->whereIn('id', $bezerros)->pluck('piquete_id')->map(fn ($i) => (int) $i)->all(), 'os bezerros na Maternidade');
        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocoloVenda)->whereNotNull('nao_feita_em')->count(), 'as etapas fechadas pela venda reabrem');
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocoloVenda)->value('interrompido_em'));
        $this->processarTodosOsEventos();
        $contrarioVenda = DB::table('lancamentos')->where('chave_idempotencia', "venda-anulada-{$versao->id}")->sole();
        $this->assertSame(['saida', '7350.00', '2026-12-10'], [$contrarioVenda->tipo, $this->d($contrarioVenda->valor), substr($contrarioVenda->data_lancamento, 0, 10)], 'a Carteira com o contrário na data da venda');
        Efeitos::de(fn () => $this->acao("/api/vendas/{$vendaOriginal}/anular", ['chave_idempotencia' => 'j4b-anular'])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('5.3 reenvio da anulação');
        $outraAnulacao = Efeitos::de(fn () => $this->acao("/api/vendas/{$vendaOriginal}/anular", ['chave_idempotencia' => 'j4b-anular-2'])->assertStatus(422));
        $outraAnulacao->nadaNovo('5.4 anular de novo, com outra chave');
        $this->assertSame('Esta venda já foi anulada em 14/12/2026.', $outraAnulacao->retorno->json('mensagem'));

        // ---- 6 a venda com uma parcela a prazo recebida não se anula ------------------------------------------------
        $parcela2Eduardo = (int) DB::table('formas_pagamento')->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrEduardo)->where('parcelas_arrendamento.numero_parcela', 2)->value('formas_pagamento.id');
        $aPrazo = Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$parcela2Eduardo}/liquidar", [
            'meio' => 'especie', 'animal_id' => $vacaC, 'valor_animal' => 5600.00, 'acerto_diferenca' => 'aberto', 'vencimento_diferenca' => '2026-12-20', 'pago_em' => '2026-12-11',
        ])->assertOk());
        $aPrazo->exatamente(['formas_pagamento' => 2, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida', 'forma_pagamento_liquidada'], '6.1 pagar com a vaca, a diferença fica a prazo');
        $vendaAPrazo = (int) DB::table('vendas')->orderByDesc('id')->value('id');
        $parcelaAPrazo = (int) DB::table('formas_pagamento')->where('diferenca_de_forma_pagamento_id', $parcela2Eduardo)->value('id');
        $this->assertNull(DB::table('formas_pagamento')->where('id', $parcelaAPrazo)->value('pago_em'));
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$parcelaAPrazo}/liquidar", ['pago_em' => '2026-12-12'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '6.2 a parcela a prazo é recebida');
        $recusaAnular = Efeitos::de(fn () => $this->acao("/api/vendas/{$vendaAPrazo}/anular", ['chave_idempotencia' => 'j4b-anular-prazo'])->assertStatus(422));
        $recusaAnular->nadaNovo('6.3 a venda nascida do pagamento com animal não se anula (a venda a prazo comum não nasce pelas rotas, ver o docblock)');
        $this->assertSame('A venda #4 é o animal entregue em pagamento de \'Parcela 2 de 12\' e não se corrige nem se anula: para voltar atrás, desfaça o pagamento de \'Parcela 2 de 12\'.', $recusaAnular->retorno->json('mensagem'));
        $this->assertSame('vendido', DB::table('animais')->where('id', $vacaC)->value('status'));

        // ---- 7 a GTA concluída tem a conclusão desfeita e é cancelada com o motivo (pacote 5) -----------------------------
        $comprarBois = Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-06 09:00:00', 'chave_idempotencia' => 'j4b-compra-bois',
            'grupos' => [
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '3150.00'],
                ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '3260.00'],
            ],
        ])->assertCreated());
        $comprarBois->exatamente(['animais' => 2, 'compra_itens' => 2, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1], ['forma_pagamento_liquidada', 'compra_concluida'], '7.0 a compra dos 2 bois');
        $bois = DB::table('compra_itens')->where('compra_id', DB::table('compras')->where('chave_idempotencia', 'j4b-compra-bois')->value('id'))->orderBy('animal_id')->pluck('animal_id')->map(fn ($i) => (int) $i)->all();
        Efeitos::de(fn () => $this->acao('/api/gtas', [
            'animal_ids' => $bois, 'destino' => 'Frigorífico Pantanal', 'valor_bruto' => 9100.00, 'data_emissao' => '2026-12-08', 'chave_idempotencia' => 'j4b-gta',
        ])->assertCreated())->exatamente(['gtas' => 1], ['gta_emitida'], '7.1 a GTA dos 2 bois');
        $gta = (int) DB::table('gtas')->value('id');
        $concluida = Efeitos::de(fn () => $this->chamar('POST', "/api/gtas/{$gta}/concluir", ['fazenda_id' => $boa, 'data' => '2026-12-09', 'chave_idempotencia' => 'j4b-gta-concluir'])->assertOk());
        $concluida->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 2, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida', 'gta_concluida'], '7.2 a GTA concluída em 09/12/2026');
        $vendaDaGta = (int) DB::table('gtas')->where('id', $gta)->value('venda_id');
        $this->assertSame(['vendido'], DB::table('animais')->whereIn('id', $bois)->pluck('status')->unique()->values()->all());
        $this->processarTodosOsEventos();
        $desfeitaGta = Efeitos::de(fn () => $this->acao("/api/gtas/{$gta}/desfazer-conclusao", ['chave_idempotencia' => 'j4b-gta-desfaz'])->assertCreated());
        $desfeitaGta->exatamente(['desfazeres' => 1, 'lancamentos_fiscais' => 1, 'vendas' => 1], ['venda_anulada', 'gta_conclusao_desfeita'], '7.3 desfazer a conclusão da GTA');
        $this->assertSame('emitida', DB::table('gtas')->where('id', $gta)->value('status'), 'a GTA volta a emitida');
        $this->assertNull(DB::table('gtas')->where('id', $gta)->value('venda_id'));
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', $bois)->pluck('status')->unique()->values()->all(), 'os 2 bois voltam ao rebanho');
        $anulacaoDaGta = DB::table('vendas')->where('venda_original_id', $vendaDaGta)->sole();
        $this->assertSame([1, '0.00'], [(int) $anulacaoDaGta->anulacao, $this->d($anulacaoDaGta->valor_bruto)], 'a venda da GTA foi anulada');
        $this->processarTodosOsEventos();
        $contrarioGta = DB::table('lancamentos')->where('chave_idempotencia', "venda-anulada-{$anulacaoDaGta->id}")->sole();
        $this->assertSame(['saida', '9100.00', '2026-12-09'], [$contrarioGta->tipo, $this->d($contrarioGta->valor), substr($contrarioGta->data_lancamento, 0, 10)], 'a Carteira com o contrário no dia da conclusão');
        Efeitos::de(fn () => $this->acao("/api/gtas/{$gta}/desfazer-conclusao", ['chave_idempotencia' => 'j4b-gta-desfaz'])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('7.4 reenvio do desfazer da conclusão');
        Efeitos::de(fn () => $this->chamar('POST', "/api/gtas/{$gta}/cancelar", ['fazenda_id' => $boa, 'motivo' => 'Comprador desistiu', 'chave_idempotencia' => 'j4b-gta-cancelar'])->assertCreated())
            ->exatamente([], ['gta_cancelada'], '7.5 cancelar a GTA com o motivo');
        $this->assertSame(['cancelada', 'Comprador desistiu'], [DB::table('gtas')->where('id', $gta)->value('status'), DB::table('gtas')->where('id', $gta)->value('motivo_cancelamento')]);
        $gtaDeNovo = Efeitos::de(fn () => $this->acao("/api/gtas/{$gta}/desfazer-conclusao", ['chave_idempotencia' => 'j4b-gta-desfaz-2'])->assertStatus(422));
        $gtaDeNovo->nadaNovo('7.6 a segunda tentativa de desfazer a conclusão é recusada');
        $this->assertSame('Não dá para desfazer de novo: a conclusão desta GTA já foi desfeita uma vez, em 14/12/2026. Para acertar o valor, use "Corrigir o valor" na venda.', $gtaDeNovo->retorno->json('mensagem'));

        // ---- 8 a morte e a transferência se desfazem ----------------------------------------------------------------
        $this->acao('/api/lotes', ['nome' => 'Garrotes', 'animal_ids' => [$garrotes1[1], $garrotes1[2]], 'chave_idempotencia' => 'j4b-lote'])->assertCreated();
        $lote = (int) DB::table('lotes')->where('nome', 'Garrotes')->value('id');
        Efeitos::de(fn () => $this->acao('/api/mortes', ['tipo' => 'morte', 'causa' => 'acidente', 'animal_ids' => [$garrotes1[0]], 'data' => '2026-12-09', 'chave_idempotencia' => 'j4b-morte'])->assertCreated())
            ->exatamente(['mortes' => 1], ['morte_registrada'], '8.1 a morte por engano');
        $morte = (int) DB::table('mortes')->value('id');
        $desfeitaMorte = Efeitos::de(fn () => $this->acao("/api/mortes/{$morte}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-morte'])->assertCreated());
        $desfeitaMorte->exatamente(['desfazeres' => 1], ['morte_desfeita'], '8.2 desfazer a morte');
        $this->assertSame('ativo', DB::table('animais')->where('id', $garrotes1[0])->value('status'));
        $morteDeNovo = Efeitos::de(fn () => $this->acao("/api/mortes/{$morte}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-morte-2'])->assertStatus(422));
        $morteDeNovo->nadaNovo('8.3 desfazer a morte de novo é recusado');
        $this->assertSame('Esta morte já foi desfeita em 14/12/2026.', $morteDeNovo->retorno->json('mensagem'));
        $transf = Efeitos::de(fn () => $this->acao('/api/transferencias', ['fazenda_destino_id' => $luzia, 'animal_ids' => [$garrotes1[1], $garrotes1[3]], 'data' => '2026-12-10', 'chave_idempotencia' => 'j4b-transf'])->assertCreated());
        $transf->exatamente(['animais' => 2, 'lote_historico' => 1, 'transferencia_animal' => 2, 'transferencias_fazenda' => 1], ['lote_animais_transferidos', 'transferencia_enviada', 'transferencia_recebida'], '8.4 a transferência de 2 animais, um do lote');
        $idTransf = (int) DB::table('transferencias_fazenda')->value('id');
        $doDestino = DB::table('animais')->where('fazenda_id', $luzia)->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertCount(2, $doDestino);
        $desfeitaTransf = Efeitos::de(fn () => $this->acao("/api/transferencias/{$idTransf}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-transf'])->assertCreated());
        $desfeitaTransf->exatamente(['desfazeres' => 1, 'lote_historico' => 1], ['lote_animais_voltaram', 'transferencia_desfeita', 'transferencia_desfeita'], '8.5 desfazer a transferência');
        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', $doDestino)->pluck('status')->unique()->values()->all(), 'os do destino ficam desfeitos');
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', [$garrotes1[1], $garrotes1[3]])->pluck('status')->unique()->values()->all(), 'os da origem voltam ativos');
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $garrotes1[1])->value('lote_id'), 'o do lote volta ao lote');
        $transfDeNovo = Efeitos::de(fn () => $this->acao("/api/transferencias/{$idTransf}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-transf-2'])->assertStatus(422));
        $transfDeNovo->nadaNovo('8.6 desfazer a transferência de novo é recusado');
        $this->assertSame('Esta transferência já foi desfeita em 14/12/2026.', $transfDeNovo->retorno->json('mensagem'));
        // Uma transferência com uma pesagem no destino: o desfazer é recusado.
        $this->acao('/api/transferencias', ['fazenda_destino_id' => $luzia, 'animal_ids' => [$garrotes1[4]], 'data' => '2026-12-11', 'chave_idempotencia' => 'j4b-transf-2'])->assertCreated();
        $idTransf2 = (int) DB::table('transferencias_fazenda')->orderByDesc('id')->value('id');
        $noDestino = (int) DB::table('animais')->where('fazenda_id', $luzia)->where('status', 'ativo')->value('id');
        $this->chamar('POST', '/api/pesagens', ['fazenda_id' => $luzia, 'modo' => 'curral', 'lote_id' => null, 'data' => '2026-12-12', 'chave_idempotencia' => 'j4b-pesagem-destino', 'pesagens' => [['animal_id' => $noDestino, 'peso' => 351.5]]])->assertCreated();
        $comPesagem = Efeitos::de(fn () => $this->acao("/api/transferencias/{$idTransf2}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-transf-pesagem'])->assertStatus(422));
        $comPesagem->nadaNovo('8.7 a transferência com pesagem no destino não se desfaz');
        $this->assertSame("Não dá para desfazer: o garrote nº {$noDestino} foi pesado na Fazenda Santa Luzia em 12/12/2026.", $comPesagem->retorno->json('mensagem'));
        $this->assertSame('ativo', DB::table('animais')->where('id', $noDestino)->value('status'));

        // ---- 9 desfazem-se a troca, o nascimento, a desmama, a categoria, a pesagem, o uso do estoque, a divisão do lote,
        //        o exame, o protocolo, o cio e o leite -------------------------------------------------------------------
        // a troca
        Efeitos::de(fn () => $this->acao('/api/trocas', ['contraparte' => 'Fazenda Rio Claro', 'data' => '2026-12-11', 'animal_ids' => [$garrotes1[3]], 'valor_combinado' => 3900.00, 'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Brahman']], 'chave_idempotencia' => 'j4b-troca'])->assertCreated())
            ->exatamente(['animais' => 1, 'trocas_animais' => 1], ['troca_registrada'], '9.1 a troca');
        $idTroca = (int) DB::table('trocas_animais')->value('id');
        $touro = (int) DB::table('animais')->where('raca', 'Brahman')->value('id');
        $this->assertSame('trocado', DB::table('animais')->where('id', $garrotes1[3])->value('status'));
        Efeitos::de(fn () => $this->acao("/api/trocas/{$idTroca}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-troca'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['troca_desfeita'], '9.1 desfazer a troca');
        $this->assertSame(['ativo', 'desfeito'], [DB::table('animais')->where('id', $garrotes1[3])->value('status'), DB::table('animais')->where('id', $touro)->value('status')], 'o que saiu volta; o que entrou fica desfeito');
        // o nascimento e a desmama
        Efeitos::de(fn () => $this->acao('/api/nascimentos', ['modo' => 'varios', 'data' => '2026-12-07', 'machos' => 2, 'femeas' => 0, 'raca' => 'Nelore', 'piquete_id' => $maternidade, 'chave_idempotencia' => 'j4b-nasc-2'])->assertCreated())
            ->exatamente(['animais' => 2, 'nascimentos' => 1], ['nascimento_registrado'], '9.2 o nascimento');
        $idNasc = (int) DB::table('nascimentos')->orderByDesc('id')->value('id');
        [$n1, $n2] = DB::table('animais')->where('tipo_origem', 'nascido_na_fazenda')->orderByDesc('id')->limit(2)->pluck('id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        Efeitos::de(fn () => $this->acao('/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => [$n1], 'data' => '2026-12-12', 'chave_idempotencia' => 'j4b-desmama'])->assertCreated())
            ->exatamente(['desmamas' => 1], ['desmama_registrada'], '9.3 a desmama');
        $this->assertSame(['jovem', '1950.00'], [DB::table('animais')->where('id', $n1)->value('categoria'), $this->d(DB::table('animais')->where('id', $n1)->value('custo_aquisicao'))]);
        $idDesmama = (int) DB::table('desmamas')->value('id');
        Efeitos::de(fn () => $this->acao("/api/desmamas/{$idDesmama}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-desmama'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['desmama_desfeita'], '9.3 desfazer a desmama');
        $this->assertSame(['bezerro', '0.00'], [DB::table('animais')->where('id', $n1)->value('categoria'), $this->d(DB::table('animais')->where('id', $n1)->value('custo_aquisicao'))], 'o custo volta a 0 e a categoria a bezerro');
        Efeitos::de(fn () => $this->acao("/api/nascimentos/{$idNasc}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-nasc'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['nascimento_desfeito'], '9.2 desfazer o nascimento');
        $this->assertSame(['desfeito'], DB::table('animais')->whereIn('id', [$n1, $n2])->pluck('status')->unique()->values()->all());
        // a mudança de categoria
        Efeitos::de(fn () => $this->acao('/api/reclassificacoes/categoria', ['categoria' => 'adulto', 'animal_ids' => [$garrotes1[0]], 'data' => '2026-12-11', 'chave_idempotencia' => 'j4b-categoria'])->assertCreated())
            ->exatamente(['reclassificacoes_categoria' => 1], ['reclassificacao_categoria_registrada'], '9.4 a mudança de categoria');
        $this->assertSame('adulto', DB::table('animais')->where('id', $garrotes1[0])->value('categoria'));
        $idCategoria = (int) DB::table('reclassificacoes_categoria')->value('id');
        Efeitos::de(fn () => $this->acao("/api/reclassificacoes/categoria/{$idCategoria}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-categoria'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['reclassificacao_categoria_desfeita'], '9.4 desfazer a categoria');
        $this->assertSame('jovem', DB::table('animais')->where('id', $garrotes1[0])->value('categoria'));
        // a pesagem
        Efeitos::de(fn () => $this->acao('/api/pesagens', ['modo' => 'curral', 'lote_id' => null, 'data' => '2026-12-11', 'chave_idempotencia' => 'j4b-pesagem', 'pesagens' => [['animal_id' => $garrotes1[2], 'peso' => 322.5]]])->assertCreated())
            ->exatamente(['pesagens' => 1, 'sessoes_pesagem' => 1], ['pesagem_registrada'], '9.5 a pesagem');
        $idPesagem = (int) DB::table('sessoes_pesagem')->orderByDesc('id')->value('id');
        Efeitos::de(fn () => $this->acao("/api/pesagens/{$idPesagem}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-pesagem'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['pesagem_desfeita'], '9.5 desfazer a pesagem');
        $pesoNaFicha = $this->ler("/api/animais/{$garrotes1[2]}")->assertOk()->json('pesos.0');
        $this->assertSame([322.5, 'Ana Ribeiro'], [$pesoNaFicha['peso'], $pesoNaFicha['desfeita']['por'] ?? null], 'a pesagem desfeita continua na ficha, marcada');
        // o uso do estoque
        Efeitos::de(fn () => $this->acao("/api/insumos/{$vacina}/usos", ['data' => '2026-12-12', 'quantidade' => 8, 'unidade' => 'dose', 'finalidade' => 'Vacinar no curral', 'chave_idempotencia' => 'j4b-uso'])->assertCreated())
            ->exatamente(['consumos_insumo' => 1], ['consumo_insumo_registrado'], '9.6 o uso do estoque');
        $this->assertEquals(42, DB::table('insumos')->where('id', $vacina)->value('quantidade'));
        $idUso = (int) DB::table('consumos_insumo')->orderByDesc('id')->value('id');
        Efeitos::de(fn () => $this->acao("/api/insumos/usos/{$idUso}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-uso'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['uso_de_insumo_desfeito'], '9.6 desfazer o uso');
        $this->assertEquals(50, DB::table('insumos')->where('id', $vacina)->value('quantidade'), 'as 8 doses voltam');
        // a divisão do lote
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/dividir", ['nome' => 'Garrotes B', 'animal_ids' => [$garrotes1[2]], 'chave_idempotencia' => 'j4b-dividir'])->assertCreated())
            ->exatamente(['lote_historico' => 2, 'lote_operacoes' => 1, 'lotes' => 1], ['lote_dividido'], '9.7 a divisão do lote');
        $this->assertNotSame($lote, (int) DB::table('animais')->where('id', $garrotes1[2])->value('lote_id'));
        $idOperacao = (int) DB::table('lote_operacoes')->orderByDesc('id')->value('id');
        Efeitos::de(fn () => $this->acao("/api/lotes/operacoes/{$idOperacao}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-dividir'])->assertCreated())
            ->exatamente(['desfazeres' => 1, 'lote_historico' => 2], ['divisao_de_lote_desfeita'], '9.7 desfazer a divisão');
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $garrotes1[2])->value('lote_id'), 'o garrote volta ao lote');
        // o cio e o exame (DE21): o exame que se apoia no cio segura o desfazer do cio
        Efeitos::de(fn () => $this->acao('/api/marcacoes-cio', ['vaca_id' => $vacaA, 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-12-01 06:30:00', 'chave_idempotencia' => 'j4b-cio-a'])->assertCreated())
            ->exatamente(['marcacoes_cio' => 1], ['marcacao_cio_registrada'], '9.8 o cio da vaca');
        $cioA = (int) DB::table('marcacoes_cio')->orderByDesc('id')->value('id');
        Efeitos::de(fn () => $this->acao('/api/confirmacoes-prenhez', ['vaca_id' => $vacaA, 'resultado' => 'positivo', 'tipo_exame' => 'ultrassom', 'data_confirmacao' => '2026-12-12', 'chave_idempotencia' => 'j4b-exame'])->assertCreated())
            ->exatamente(['confirmacoes_prenhez' => 1], ['confirmacao_prenhez_registrada'], '9.8 o exame');
        $idExame = (int) DB::table('confirmacoes_prenhez')->value('id');
        $this->assertSame(['cio', '2026-12-01'], [DB::table('confirmacoes_prenhez')->value('base_parto'), substr((string) DB::table('confirmacoes_prenhez')->value('data_base_parto'), 0, 10)]);
        $cioPreso = Efeitos::de(fn () => $this->acao("/api/marcacoes-cio/{$cioA}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-cio-a'])->assertStatus(422));
        $cioPreso->nadaNovo('9.8 o cio que o exame usa não se desfaz');
        $this->assertSame('Não dá para desfazer: a vaca nº 1 teve a prenhez conferida em 12/12/2026. Desfaça o exame antes.', $cioPreso->retorno->json('mensagem'));
        Efeitos::de(fn () => $this->acao("/api/confirmacoes-prenhez/{$idExame}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-exame'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['confirmacao_prenhez_desfeita'], '9.8 desfazer o exame');
        $exameLido = $this->ler('/api/confirmacoes-prenhez')->assertOk()->json('confirmacoes.0');
        $this->assertSame('Ana Ribeiro', $exameLido['desfeita']['por'], 'a lista mantém o exame, marcado desfeito');
        Efeitos::de(fn () => $this->acao("/api/marcacoes-cio/{$cioA}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-cio-a'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['marcacao_cio_desfeita'], '9.8 agora o cio se desfaz');
        // o protocolo
        Efeitos::de(fn () => $this->acao("/api/protocolos-reprodutivos/{$protocoloVenda}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-protocolo'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['protocolo_reprodutivo_desfeito'], '9.9 desfazer o protocolo');
        $protocoloEtapa = Efeitos::de(fn () => $this->chamar('POST', "/api/protocolos-reprodutivos/{$protocoloVenda}/etapas", ['fazenda_id' => $boa, 'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-14'])->assertStatus(422));
        $protocoloEtapa->nadaNovo('9.9 o protocolo desfeito não cumpre etapa');
        $this->assertSame('Este protocolo já foi desfeito em 14/12/2026.', $protocoloEtapa->retorno->json('mensagem'));
        // o leite
        Efeitos::de(fn () => $this->acao('/api/producoes-leiteiras', ['animal_id' => $vacaA, 'data_producao' => '2026-12-12', 'quantidade_total' => 38.5, 'quantidade_vendida' => 21.25, 'chave_idempotencia' => 'j4b-leite'])->assertCreated())
            ->exatamente(['producoes_leiteiras' => 1], ['producao_leiteira_registrada'], '9.10 o leite');
        $idLeite = (int) DB::table('producoes_leiteiras')->value('id');
        Efeitos::de(fn () => $this->acao("/api/producoes-leiteiras/{$idLeite}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-leite'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['producao_leiteira_desfeita'], '9.10 desfazer o leite');
        $leiteDeNovo = Efeitos::de(fn () => $this->acao("/api/producoes-leiteiras/{$idLeite}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-leite-2'])->assertStatus(422));
        $leiteDeNovo->nadaNovo('9.10 desfazer o leite de novo é recusado');
        $this->assertSame('Este lançamento de leite já foi desfeito em 14/12/2026.', $leiteDeNovo->retorno->json('mensagem'));

        // ---- 10 o fato antes da chegada (FD2) e depois da saída (DP3) é recusado --------------------------------------
        $antesDaChegada = Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$garrotes1[0]], 'insumo_id' => $vacina, 'quantidade' => 1, 'descricao' => 'Vacinação antes da chegada', 'data_aplicacao' => '2026-12-01 08:00:00', 'chave_idempotencia' => 'j4b-saude-antes',
        ])->assertStatus(422));
        $antesDaChegada->nadaNovo('10.1 a vacina antes da chegada é recusada');
        $this->assertSame('O garrote nº 5 chegou à fazenda em 03/12/2026. A data não pode ser antes disso.', $antesDaChegada->retorno->json('mensagem'));
        $this->assertSame('vendido', DB::table('animais')->where('id', $vacaC)->value('status'));
        $depoisDaSaida = Efeitos::de(fn () => $this->acao('/api/eventos-saude', [
            'animal_ids' => [$vacaC], 'insumo_id' => $vacina, 'quantidade' => 1, 'descricao' => 'Vacinação depois da saída', 'data_aplicacao' => '2026-12-13 08:00:00', 'chave_idempotencia' => 'j4b-saude-depois',
        ])->assertStatus(422));
        $depoisDaSaida->nadaNovo('10.2 a vacina depois da saída é recusada');
        $this->assertSame('A vaca nº 3 saiu do rebanho em 11/12/2026. A data não pode ser depois disso.', $depoisDaSaida->retorno->json('mensagem'));

        // ---- 11 o contrato de João Pereira, com a 1ª parcela paga, não se desfaz --------------------------------------
        $forma1 = $formaDaParcela(1);
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$forma1}/liquidar", ['pago_em' => '2026-12-08'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '11.1 a 1ª parcela paga');
        $contratoPreso = Efeitos::de(fn () => $this->acao("/api/arrendamentos/{$arrJoao}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-arr-1'])->assertStatus(422));
        $contratoPreso->nadaNovo('11.2 o contrato com parcela paga não se desfaz');
        $this->assertSame('Não dá para desfazer: a 1ª parcela, de R$ 2.250,00, foi paga em 08/12/2026. Desfaça esse pagamento antes.', $contratoPreso->retorno->json('mensagem'));
        foreach ([$forma1, $forma2] as $forma) {
            Efeitos::de(fn () => $this->acao("/api/formas-pagamento/{$forma}/desfazer-pagamento", ['chave_idempotencia' => "j4b-desfaz-pgto-{$forma}"])->assertCreated())
                ->exatamente(['desfazeres' => 1], ['forma_pagamento_desfeita'], '11.3 desfazer o pagamento da parcela');
        }
        $pendentesDoContrato = fn (): int => DB::table('formas_pagamento')->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrJoao)->whereNull('formas_pagamento.pago_em')->whereNull('formas_pagamento.cancelada_em')->count();
        $this->assertSame(24, $pendentesDoContrato());
        $desfeitoContrato = Efeitos::de(fn () => $this->acao("/api/arrendamentos/{$arrJoao}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-arr-2'])->assertCreated());
        $desfeitoContrato->exatamente(['desfazeres' => 1], ['arrendamento_desfeito'], '11.4 desfazer o contrato');
        $this->assertSame(0, $pendentesDoContrato(), 'as 24 parcelas saem das Pendentes');
        $this->assertSame(24, DB::table('formas_pagamento')->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrJoao)->whereNotNull('formas_pagamento.cancelada_em')->count(), 'ficam canceladas');
        $naPendentes = fn (): array => collect($this->ler('/api/formas-pagamento')->assertOk()->json('formas_pagamento'))->whereNull('pago_em')->whereNull('cancelada_em')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame([], array_values(array_intersect($naPendentes(), [$forma1, $forma2])), 'nenhuma das parcelas do contrato desfeito aparece nas Pendentes');
        $contratoDeNovo = Efeitos::de(fn () => $this->acao("/api/arrendamentos/{$arrJoao}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-arr-3'])->assertStatus(422));
        $contratoDeNovo->nadaNovo('11.5 desfazer o contrato de novo é recusado');
        $this->assertSame('Este arrendamento já foi desfeito em 14/12/2026.', $contratoDeNovo->retorno->json('mensagem'));

        // ---- 12 o contrato de Maria Souza é encerrado num dia do mês passado ------------------------------------------
        $this->acao('/api/fornecedores', ['nome' => 'Maria Souza', 'chave_idempotencia' => 'j4b-forn-maria'])->assertCreated();
        $maria = (int) DB::table('fornecedores')->where('nome', 'Maria Souza')->value('id');
        Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $maria, 'valor_parcela' => 1380.00, 'periodicidade' => 'mensal', 'data_inicio' => '2024-12-01', 'data_fim' => '2027-11-30',
            'parcelas_antes' => 24, 'chave_idempotencia' => 'j4b-arrend-maria',
        ])->assertCreated())->exatamente(['arrendamentos' => 1, 'formas_pagamento' => 12, 'obrigacoes_financeiras' => 12, 'parcelas_arrendamento' => 12], ['arrendamento_registrado'], '12.0 o contrato de Maria Souza');
        $arrMaria = (int) DB::table('arrendamentos')->where('fornecedor_id', $maria)->value('id');
        $formasDeMaria = fn () => DB::table('formas_pagamento')->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrMaria)->orderBy('parcelas_arrendamento.numero_parcela')->select('formas_pagamento.id', 'formas_pagamento.pago_em', 'formas_pagamento.cancelada_em', 'parcelas_arrendamento.numero_parcela')->get();
        $paga25 = (int) $formasDeMaria()->firstWhere('numero_parcela', 25)->id;
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$paga25}/liquidar", ['pago_em' => '2026-12-10'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '12.1 a parcela 25 paga adiantada');
        $encerrar = fn (string $chave) => $this->acao("/api/arrendamentos/{$arrMaria}/encerrar", ['data' => '2026-11-15', 'como_terminou' => 'retomada', 'observacao' => 'O dono retomou a terra', 'chave_idempotencia' => $chave]);
        $encerramentoPreso = Efeitos::de(fn () => $encerrar('j4b-encerrar-1')->assertStatus(422));
        $encerramentoPreso->nadaNovo('12.2 a parcela paga depois do dia segura o encerramento');
        $this->assertSame('Não dá para encerrar em 15/11/2026: a 25ª parcela, que vence em 01/01/2027, foi paga em 10/12/2026. Desfaça esse pagamento antes.', $encerramentoPreso->retorno->json('mensagem'));
        Efeitos::de(fn () => $this->acao("/api/formas-pagamento/{$paga25}/desfazer-pagamento", ['chave_idempotencia' => 'j4b-desfaz-pgto-maria'])->assertCreated())
            ->exatamente(['desfazeres' => 1], ['forma_pagamento_desfeita'], '12.3 desfazer o pagamento');
        $encerrado = Efeitos::de(fn () => $encerrar('j4b-encerrar-2')->assertCreated());
        $encerrado->exatamente(['encerramentos_arrendamento' => 1], ['arrendamento_encerrado'], '12.4 o encerramento');
        $this->assertSame(12, $formasDeMaria()->whereNotNull('cancelada_em')->count(), 'as parcelas que vencem depois do dia saem das Pendentes');
        $this->assertSame([], array_values(array_intersect($naPendentes(), $formasDeMaria()->pluck('id')->map(fn ($i) => (int) $i)->all())));
        $idEncerramento = (int) DB::table('encerramentos_arrendamento')->value('id');
        $desfazEncerramento = Efeitos::de(fn () => $this->acao("/api/encerramentos-arrendamento/{$idEncerramento}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-encerramento'])->assertCreated());
        $desfazEncerramento->exatamente(['desfazeres' => 1], ['encerramento_arrendamento_desfeito'], '12.4 desfazer o encerramento');
        $this->assertSame(12, $formasDeMaria()->whereNull('cancelada_em')->count(), 'as parcelas voltam');
        $this->assertSame(12, count(array_intersect($naPendentes(), $formasDeMaria()->pluck('id')->map(fn ($i) => (int) $i)->all())));
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$paga25}/liquidar", ['pago_em' => '2026-12-13'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '12.5 uma delas se paga');
        $encerramentoDeNovo = Efeitos::de(fn () => $this->acao("/api/encerramentos-arrendamento/{$idEncerramento}/desfazer", ['chave_idempotencia' => 'j4b-desfaz-encerramento-2'])->assertStatus(422));
        $encerramentoDeNovo->nadaNovo('12.6 desfazer o encerramento de novo é recusado');
        $this->assertSame('Este encerramento já foi desfeito em 14/12/2026.', $encerramentoDeNovo->retorno->json('mensagem'));

        // ---- 13 a Carteira fecha: cada desfazer tem o seu lançamento contrário -----------------------------------------
        $this->processarTodosOsEventos();
        $this->assertSame(0, DB::table('eventos_dominio')->where('status_consequencia', '!=', 'concluido')->count(), 'todo evento processado');
        $lanc = DB::table('lancamentos')->get();
        $this->assertCount(29, $lanc);
        $this->assertSame($lanc->count(), $lanc->pluck('chave_idempotencia')->unique()->count(), 'nenhum lançamento em dobro');
        $saldo = $lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor);
        // Só ficou de pé: a compra de R$ 14.250,00, a vacina de R$ 320,00, os R$ 1.200,00 que sobraram da vaca (R$ 5.600,00 contra a parcela de R$ 4.400,00)
        // a parcela 25 de Maria Souza, de R$ 1.380,00, e a compra dos 2 bois da GTA (R$ 3.150,00 + R$ 3.260,00). Tudo o mais foi desfeito e tem o lançamento contrário
        // (a venda da GTA, de R$ 9.100,00, entra e sai no mesmo dia).
        $this->assertSame('-21160.00', $this->d($saldo), '-14.250,00 - 320,00 + 1.200,00 - 1.380,00 - 6.410,00');
        $pagos = $this->ler('/api/pagos-e-recebidos')->assertOk()->json();
        $this->assertSame('-21160.00', $this->d((float) $pagos['total_recebido'] - (float) $pagos['total_pago']), 'Pagos e recebidos fecha com o saldo da Carteira');
        $this->assertNotEmpty($pagos['desfeitos'], 'o que se desfez aparece na lista dos desfeitos');
    }
}
