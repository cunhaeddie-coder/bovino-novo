<?php

namespace Tests\Feature\Jornadas;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * J4a (DE20), do zero ao rebanho completo, INTEIRA (a primeira parte veio na E4-A8.00; os passos 12, 13 e 16 vieram na E4-A8.02, com os pacotes 5 e 6
 * no ar): do banco vazio, Ana (dona) e Bruno (gerente) usam o que a etapa 4 deixou no ar (Rebanho, Financeiro, Pesagem, Estoque, Arrendamento,
 * separação e GTA, funcionários). Só caminhos de uso: o usuário, as duas fazendas do mesmo CPF e o gerente nascem como em `MontaElenco`, e tudo o
 * mais é rota HTTP com a sessão do login. Cada passo confere TODAS as tabelas e os eventos exatos (`Efeitos`); valores diferentes em tudo (R3).
 *
 * O elenco: Ana Ribeiro (dona, CPF 390.533.447-05), "Fazenda Boa Esperança" e "Fazenda Santa Luzia" (as duas do CPF dela); Bruno Costa
 * (gerente da Boa Esperança); fornecedores "Agropecuária Vale Verde" (animais), "Casa Agropecuária Planalto" (insumos), "João Pereira"
 * e "Maria Souza" (arrendamentos). O "hoje" é 14/12/2026 (`Carbon::setTestNow`).
 *
 * Diferenças entre a DE20 e o código (o teste segue o código e diz aqui):
 *  - Passo 2: a DE20 pede 5 garrotes de 5 preços diferentes, com 1.540 kg no total, e as pesagens marcadas "média". Pelas rotas isso não fecha: só o
 *    grupo de mais de um animal vira média, e um grupo tem um preço só. O teste compra 5 grupos de 1 animal (preços de R$ 2.700,00 a R$ 3.000,00, pesos
 *    de 280, 295, 308, 322 e 335 kg, soma 1.540) e as 5 pesagens ficam "chegada" SEM a marca de média. A média é provada no passo 6 (o lote pela média).
 *  - Passo 14: "paga a 2ª parcela de uma compra" não existe pelas rotas: `POST /api/compras` e `POST /api/vendas` só criam conta à vista (as parcelas
 *    declaradas moram no serviço, sem rota). O "Pago em" escolhido fica provado na 2ª parcela do contrato de João Pereira (que só existe depois do passo 17,
 *    por isso o passo 14 vem depois do 18 no teste).
 *  - Passo 3: o "piquete da mãe" pede um piquete, que a DE20 não cria: a Estrela vai a "Piquete Maternidade" antes do parto.
 *  - Passo 11: "3 novilhas, uma do lote" pede 3 novilhas; só 2 fêmeas foram desmamadas no passo 4 (e uma virou vaca no 5). O teste desmama mais 2 e forma o
 *    lote "Novilhas" com uma delas antes de transferir.
 *  - Passo 12: os 4 separados são 4 machos nascidos na fazenda (um desmamado no passo 4, de R$ 1.950,00, um desmamado no 11.0 com o valor novo de R$ 2.100,00 e 2 ainda bezerros, de custo zero; os 3 que saem têm custos diferentes: 1.950,00, 2.100,00 e zero, CPV 4.050,00); os 3 que saem e o quarto, que volta a ficar livre.
 *    O passo 13 emite a GTA de 2 dos garrotes comprados (a frase do bem é "boi" só para o macho adulto; aqui o rótulo não é conferido). A venda da
 *    GTA, ao ser corrigida, grava só a diferença: o lançamento contrário de R$ 1.180,00 (a Carteira soma 7.900,00 - 1.180,00 = 6.720,00).
 *  - Passo 16: a DE20 pede só "desliga um funcionário"; o teste o contrata antes (16.1) pela rota, e o "Desligado em" é conferido na leitura.
 *  - O sumiço grava o evento `morte_registrada` (com `tipo: sumico`), (não há `sumico_registrado`); a volta grava `animal_voltou`.
 *  - O worker de eventos leva 50 por rodada (`OutboxService::processarPendentes`): a J4a tem mais de 50 eventos e roda o worker até esvaziar
 *    (`processarTodosOsEventos`), como a homologação faz de minuto em minuto.
 *
 * Passo da DE20 (a frase) -> passo do teste e asserção:
 *
 * | Passo | Frase | Passo no teste | Asserção |
 * |---|---|---|---|
 * | 1 | Ana informa o valor de desmama (R$ 1.950,00 e R$ 1.780,00) | 1.1 | +1 configuração e +1 histórico; `configuracao_fazenda_alterada`; os dois valores na linha |
 * | 1 | cadastra o rebanho existente (a Estrela e mais 2 vacas, sem `data_entrada`) | 1.2, 1.3 | +3 animais, +1 entrada; os 3 sem `data_entrada`; `nome_do_animal_alterado` |
 * | 1 | cadastra um fornecedor | 1.4 | +1 fornecedor; `fornecedor_cadastrado` |
 * | 2 | Bruno compra 5 garrotes, com o peso na chegada de 1.540 kg | 2 | +5 animais com `data_entrada`, +1 sessão `chegada`, +5 pesagens (soma 1.540), a compra, a forma e a obrigação; 5 `pesagem_registrada`, `forma_pagamento_liquidada`, `compra_concluida`; os custos exatos |
 * | 3 | Nascimentos: a bezerra da Estrela e 5 machos e 4 fêmeas sem a mãe | 3.1, 3.2 | +2 nascimentos, +10 animais; `nascimento_registrado` x2; a bezerra no piquete da mãe, categoria bezerro, custo zero, `data_entrada` |
 * | 4 | Bruno desmama 2 machos e 2 fêmeas; ficam garrotes e novilhas de R$ 1.950,00 e R$ 1.780,00, "estimado" | 4 | +1 desmama; `desmama_registrada`; custos 1.950,00 e 1.780,00 com `custo_e_estimativa`; quem não desmamou fica com zero; reenvio sem rastro; desmamar a vaca recusado com a frase da API |
 * | 5 | Ana muda uma novilha para vaca, corrige a raça (Nelore -> Girolando) e dá o brinco 2041 | 5.1, 5.2, 5.3 | `reclassificacao_categoria_registrada` sem mudar o custo; 2 x `cadastro_do_animal_corrigido` na trilha; raça e identificação gravadas |
 * | 6 | Bruno pesa 3 garrotes no curral e um lote pela média; a ficha mostra o ganho por dia | 6.1, 6.2 | +1 sessão e +3 pesagens; +1 sessão e +5 pesagens; na ficha: ganho 5,55 (335,5 - 280 em 10 dias), 4,50 com a marca de média, chegada sem ganho |
 * | 7 | Bruno divide o lote Garrotes: 2 vão para "Garrotes pesados" | 7 | +1 lote, +1 operação, +2 históricos; `lote_dividido`; 2 animais no lote novo e 3 no antigo |
 * | 8 | Ana cadastra o arame em embalagem de 1.000 m, compra 10 bolas a R$ 620,00, usa 650 m e converte 12 frascos de vacina em 600 doses | 8.1 a 8.4 | estoque 10.000 m, depois 9.350 m; compra de R$ 6.200,00; `consumo_insumo_registrado`; a vacina de 12 frascos (R$ 1.143,60) vira 600 doses; +1 conversão |
 * | 9 | Um raio mata uma vaca; um garrote some e volta | 9.1 a 9.3 | `morto`, `sumido`, de volta `ativo`; a segunda morte da mesma vaca é recusada com a frase da API, sem rastro |
 * | 10 | Ana troca 2 garrotes por um touro, num acordo de R$ 5.900,00, sem dinheiro | 10 | +1 troca, +1 animal (custo 5.900,00); os 2 `trocado`; nenhuma conta nova |
 * | 11 | Ana transfere 3 novilhas, uma do lote, para a Santa Luzia; a ficha no destino diz "Veio da Fazenda Boa Esperança em ..." | 11 | +3 animais no destino com o custo; os de origem `transferido`; a do lote sai do lote; `lote_animais_transferidos`, `transferencia_enviada`, `transferencia_recebida`; a frase da ficha |
 * | 12 | Bruno separa 4 animais por R$ 11.000,00 e conclui com 3 e R$ 8.400,00, na data escolhida; o quarto volta a ficar livre | 12.1 a 12.3 | `separacoes_venda` +1; `separacao_venda_registrada`; a venda de R$ 8.400,00 em 11/12/2026 (+3 `venda_animal`); `separacao_venda_concluida`; o combinado de R$ 11.000,00 fica; o quarto `ativo` sem `data_saida`; o dia antes da separação recusado com a frase da API; concluir de novo é reenvio sem rastro |
 * | 13 | Bruno emite uma GTA de 2 bois, conclui com "Concluída em" e corrige o valor (R$ 1.180,00 a menos) | 13.1 a 13.3 | `gtas` +1, `gta_emitida`; a conclusão em 13/12/2026 (a venda de R$ 7.900,00, 2 animais `vendido` com `data_saida` do dia); `venda_corrigida` para R$ 6.720,00 |
 * | 14 | Ana paga uma parcela com "Pago em" escolhido | 14 | `forma_pagamento_liquidada`; o `pago_em` é o escolhido; pagar de novo não muda; data no futuro recusada |
 * | 15 | Uma vaca em protocolo é vendida: as etapas que faltam ficam "não feitas" e o protocolo, interrompido | 15 | a venda (CPV 4.300,00); a etapa `retirada_ia` com `nao_feita_em`, a frase da lista; `interrompido_em`; a etapa recusada com a frase da API |
 * | 17 | Ana arrenda o pasto de João Pereira: R$ 2.250,00 por mês, 24 parcelas | 17 | +1 arrendamento, +24 parcelas, +24 obrigações, +24 formas; `arrendamento_registrado`; "Parcela k de 24", "Arrendamento", João Pereira; o Painel conta 24 pendentes, 12 vencidas; fim torto recusado |
 * | 18 | Ana lança o contrato antigo de Maria Souza: nascem só as que faltam; a Carteira não muda | 18 | +12 parcelas, obrigações e formas (da 25 à 36 de 36); sem lançamento; mais parcelas pagas antes que vencidas, recusado |
 * | 16 | Ana desliga um funcionário com "Desligado em" | 16.1 a 16.4 | +1 funcionário (`funcionario_contratado`); desligar antes da contratação recusado; `funcionario_desligado` com `data_desligamento` 05/12/2026; a leitura diz o dia e "Ana Ribeiro"; desligar de novo não muda nada |
 * | 19 | Bruno paga a 1ª parcela de João Pereira com "Pago em" escolhido; a Carteira tem -R$ 2.250,00 nesse dia e o Painel, uma conta pendente a menos | 19, 20 | o Painel de 36 para 34 pendentes (a 14 e a 19); o lançamento de -2.250,00 em 08/12/2026 |
 * | todos | O dinheiro de tudo fecha na Carteira e em Pagos e recebidos | 20 | 9 lançamentos (com a venda da separação, a da GTA e a diferença da correção); saldo -5.853,60 = recebido (20.240,00) - pago (26.093,60) em Pagos e recebidos |
 */
class J4aRebanhoCompletoTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private const ANA = 'ana.ribeiro@boaesperanca.test';

    private const BRUNO = 'bruno.costa@boaesperanca.test';

    private function d(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    public function test_j4a_do_banco_vazio_ate_o_rebanho_completo(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');

        // ---- 0 o banco está vazio ---------------------------------------------------------
        foreach (['usuarios', 'fazendas', 'animais', 'fornecedores', 'compras', 'lotes', 'vendas', 'eventos_dominio', 'contas', 'lancamentos', 'arrendamentos', 'desmamas', 'nascimentos', 'sessoes_pesagem'] as $tabela) {
            $this->assertSame(0, DB::table($tabela)->count(), "{$tabela} deve começar vazia");
        }

        // ---- 0 o elenco: Ana, dona de duas fazendas do CPF dela; Bruno, gerente da Boa Esperança --------
        $this->elencoDoProdutor('Ana Ribeiro', self::ANA, 'Fazenda Boa Esperança', 'MS', '39053344705', 'feminino');
        $boa = $this->fazendaId;
        $ana = $this->donoId;
        Efeitos::de(fn () => $this->chamar('POST', '/api/fazendas', [
            'nome' => 'Fazenda Santa Luzia', 'estado' => 'MS', 'documento' => '39053344705', 'chave_idempotencia' => 'j4a-santa-luzia',
        ])->assertCreated())->exatamente(['fazendas' => 1, 'papeis' => 1], ['fazenda_criada'], '0 a segunda fazenda do CPF de Ana');
        $luzia = (int) DB::table('fazendas')->where('nome', 'Fazenda Santa Luzia')->value('id');
        $this->assertSame(1, DB::table('titulares')->count(), 'as duas fazendas são do mesmo titular');
        $sessaoAna = $this->sessaoAtual();
        $bruno = $this->convidarEAceitar($boa, 'Bruno Costa', self::BRUNO, 'gerente');
        $sessaoBruno = $this->sessaoAtual();
        $this->usarSessao($sessaoAna);

        // ---- 1 Ana informa o valor de desmama, cadastra o rebanho existente e um fornecedor ---
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/desmama', [
            'fazenda_id' => $boa, 'valor_macho' => 1950.00, 'valor_femea' => 1780.00, 'chave_idempotencia' => 'j4a-desmama-valor',
        ])->assertOk())->exatamente(['configuracao_fazenda_historico' => 1, 'configuracoes_fazenda' => 1], ['configuracao_fazenda_alterada'], '1.1 o valor de desmama');
        $cfg = DB::table('configuracoes_fazenda')->where('fazenda_id', $boa)->first();
        $this->assertSame(['1950.00', '1780.00'], [$this->d($cfg->valor_desmama_macho), $this->d($cfg->valor_desmama_femea)]);

        Efeitos::de(fn () => $this->acao('/api/patrimonio-inicial', [
            'data_referencia' => '2026-03-01', 'chave_idempotencia' => 'j4a-rebanho',
            'grupos' => [['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4300.00']],
        ])->assertCreated())->exatamente(['animais' => 3, 'entrada_patrimonio_inicial_animais' => 3, 'entradas_patrimonio_inicial' => 1], ['patrimonio_inicial_registrado'], '1.2 o rebanho existente');
        $vacas = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $estrela = $vacas[0];
        $this->assertSame(3, DB::table('animais')->whereNull('data_entrada')->count(), 'o rebanho existente não tem data de entrada');
        Efeitos::de(fn () => $this->acao("/api/animais/{$estrela}/nome", ['nome' => 'Estrela', 'chave_idempotencia' => 'j4a-nome-estrela'])->assertOk())
            ->exatamente(['animal_cadastro_historico' => 1], ['nome_do_animal_alterado'], '1.3 o nome da Estrela');
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Agropecuária Vale Verde', 'documento' => '11222333000181', 'chave_idempotencia' => 'j4a-forn'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '1.4 o fornecedor');
        $fornecedor = (int) DB::table('fornecedores')->value('id');
        // O piquete da mãe: a Estrela vai à Maternidade (o bezerro nasce no piquete dela).
        Efeitos::de(fn () => $this->acao('/api/piquetes', ['nome' => 'Piquete Maternidade', 'dias_descanso' => 30, 'chave_idempotencia' => 'j4a-piq-mat'])->assertCreated())
            ->exatamente(['piquete_historico' => 1, 'piquetes' => 1], ['piquete_cadastrado'], '1.5 o piquete');
        $maternidade = (int) DB::table('piquetes')->value('id');
        Efeitos::de(fn () => $this->acao('/api/pastagem/movimentos', [
            'data' => '2026-12-01', 'chave_idempotencia' => 'j4a-mov-estrela', 'selecao' => ['tipo' => 'animais', 'animal_ids' => [$estrela]], 'destinos' => [['piquete_id' => $maternidade]],
        ])->assertCreated())->exatamente(['movimentos_pastagem' => 1, 'movimento_pastagem_destinos' => 1, 'movimento_pastagem_animais' => 1], ['animais_movidos'], '1.6 a Estrela no piquete');

        // ---- 2 Bruno compra 5 garrotes, com o peso na chegada -------------------------------
        $this->usarSessao($sessaoBruno);
        $pesos = [280, 295, 308, 322, 335];
        $precos = ['2700.00', '2800.00', '2850.00', '2900.00', '3000.00'];
        $grupos = [];
        foreach ($precos as $k => $preco) {
            $grupos[] = ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco, 'peso_chegada' => $pesos[$k], 'peso_chegada_por' => 'total'];
        }
        Efeitos::de(fn () => $this->acao('/api/compras', [
            'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-02 09:00:00', 'chave_idempotencia' => 'j4a-compra', 'grupos' => $grupos,
        ])->assertCreated()->assertJsonPath('compra.valor_total', '14250.00'))
            ->exatamente(['animais' => 5, 'compra_itens' => 5, 'compras' => 1, 'formas_pagamento' => 1, 'obrigacoes_financeiras' => 1, 'pesagens' => 5, 'sessoes_pesagem' => 1],
                array_merge(array_fill(0, 5, 'pesagem_registrada'), ['forma_pagamento_liquidada', 'compra_concluida']), '2 a compra dos 5 garrotes');

        $garrotes = DB::table('animais')->where('tipo_origem', 'comprado')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame(['2700.00', '2800.00', '2850.00', '2900.00', '3000.00'], DB::table('animais')->whereIn('id', $garrotes)->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->all());
        $this->assertSame(5, DB::table('animais')->whereIn('id', $garrotes)->whereDate('data_entrada', '2026-12-02')->count(), 'os comprados têm data de entrada');
        $sessaoChegada = DB::table('sessoes_pesagem')->sole();
        $this->assertSame('chegada', $sessaoChegada->modo);
        $this->assertSame([280, 295, 308, 322, 335], DB::table('pesagens')->orderBy('animal_id')->pluck('peso')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1540, (int) DB::table('pesagens')->sum('peso'), 'o peso na chegada, 1.540 kg no total');

        // ---- 3 nascimentos: a bezerra da Estrela, depois 5 machos e 4 fêmeas sem a mãe -----------
        $this->usarSessao($sessaoAna);
        $nasc = Efeitos::de(fn () => $this->acao('/api/nascimentos', [
            'modo' => 'um_a_um', 'data' => '2026-12-05', 'chave_idempotencia' => 'j4a-nasc-1',
            'filhotes' => [['mae_id' => $estrela, 'sexo' => 'femea', 'peso_nascimento' => 32.5]],
        ])->assertCreated());
        $nasc->exatamente(['animais' => 1, 'nascimentos' => 1], ['nascimento_registrado'], '3.1 a bezerra da Estrela');
        $bezerra = (int) DB::table('animais')->where('mae_id', $estrela)->value('id');
        $this->assertSame([$maternidade, 'bezerro', 'nascido_na_fazenda', '2026-12-05'], [
            (int) DB::table('animais')->where('id', $bezerra)->value('piquete_id'), DB::table('animais')->where('id', $bezerra)->value('categoria'),
            DB::table('animais')->where('id', $bezerra)->value('tipo_origem'), substr((string) DB::table('animais')->where('id', $bezerra)->value('data_entrada'), 0, 10),
        ], 'a bezerra nasce no piquete da mãe');
        Efeitos::de(fn () => $this->acao('/api/nascimentos', [
            'modo' => 'varios', 'data' => '2026-12-06', 'machos' => 5, 'femeas' => 4, 'raca' => 'Nelore', 'chave_idempotencia' => 'j4a-nasc-2',
        ])->assertCreated())->exatamente(['animais' => 9, 'nascimentos' => 1], ['nascimento_registrado'], '3.2 cinco machos e quatro fêmeas');
        $nascidos = DB::table('animais')->where('tipo_origem', 'nascido_na_fazenda')->orderBy('id')->get();
        $this->assertCount(10, $nascidos);
        $this->assertSame(10, $nascidos->whereNotNull('data_entrada')->count(), 'todos com data de entrada');
        $novos = DB::table('animais')->where('tipo_origem', 'nascido_na_fazenda')->whereNull('mae_id')->orderBy('id')->get();
        $machos = $novos->where('sexo', 'macho')->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
        $femeas = $novos->where('sexo', 'femea')->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
        $this->assertSame([5, 4], [count($machos), count($femeas)]);

        // ---- 4 Bruno desmama 2 machos e 2 fêmeas nascidos na fazenda --------------------------
        $this->usarSessao($sessaoBruno);
        $desmamados = [$machos[0], $machos[4], $femeas[0], $femeas[1]];
        Efeitos::de(fn () => $this->acao('/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => $desmamados, 'data' => '2026-12-10', 'chave_idempotencia' => 'j4a-desmama'])->assertCreated())
            ->exatamente(['desmamas' => 1], ['desmama_registrada'], '4 a desmama');
        Efeitos::de(fn () => $this->acao('/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => $desmamados, 'data' => '2026-12-10', 'chave_idempotencia' => 'j4a-desmama'])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('4 reenvio da desmama');
        $recusaDesmama = Efeitos::de(fn () => $this->acao('/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => [$estrela], 'data' => '2026-12-10', 'chave_idempotencia' => 'j4a-desmama-vaca'])->assertStatus(422));
        $recusaDesmama->nadaNovo('4 desmamar a vaca é recusado');
        $this->assertSame('A vaca nº 1 não é bezerra: só se desmama bezerro ou bezerra.', $recusaDesmama->retorno->json('mensagem'));
        $linhas = DB::table('animais')->whereIn('id', $desmamados)->orderBy('id')->get();
        $this->assertSame(['jovem'], $linhas->pluck('categoria')->unique()->values()->all());
        $this->assertSame(['1950.00', '1950.00', '1780.00', '1780.00'], $linhas->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->all());
        $this->assertSame([1], $linhas->pluck('custo_e_estimativa')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'marcados "estimado"');
        $this->assertSame(['0.00'], DB::table('animais')->whereIn('id', [$machos[1], $machos[2], $femeas[2]])->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->unique()->values()->all(), 'quem não desmamou fica com custo zero');

        // ---- 5 Ana muda uma novilha para vaca, corrige a raça de um garrote e dá o brinco 2041 ----
        $this->usarSessao($sessaoAna);
        $novilha = $femeas[0];
        Efeitos::de(fn () => $this->acao('/api/reclassificacoes/categoria', ['categoria' => 'adulto', 'animal_ids' => [$novilha], 'data' => '2026-12-11', 'chave_idempotencia' => 'j4a-categoria'])->assertCreated())
            ->exatamente(['reclassificacoes_categoria' => 1], ['reclassificacao_categoria_registrada'], '5.1 a novilha vira vaca');
        $this->assertSame('adulto', DB::table('animais')->where('id', $novilha)->value('categoria'));
        $this->assertSame('1780.00', $this->d(DB::table('animais')->where('id', $novilha)->value('custo_aquisicao')), 'mudar a categoria não muda o custo');
        $garroteCorrigido = $garrotes[2];
        Efeitos::de(fn () => $this->acao("/api/animais/{$garroteCorrigido}/corrigir-cadastro", ['raca' => 'Girolando', 'motivo' => 'A raça estava errada na compra', 'chave_idempotencia' => 'j4a-raca'])->assertCreated())
            ->exatamente(['animal_cadastro_historico' => 1], ['cadastro_do_animal_corrigido'], '5.2 a raça do garrote');
        Efeitos::de(fn () => $this->acao("/api/animais/{$garroteCorrigido}/corrigir-cadastro", ['identificacao' => '2041', 'chave_idempotencia' => 'j4a-brinco'])->assertCreated())
            ->exatamente(['animal_cadastro_historico' => 1], ['cadastro_do_animal_corrigido'], '5.3 o brinco 2041');
        $this->assertSame(['Girolando', '2041'], [DB::table('animais')->where('id', $garroteCorrigido)->value('raca'), DB::table('animais')->where('id', $garroteCorrigido)->value('identificacao')]);

        // ---- 6 Bruno pesa 3 garrotes no curral e um lote pela média --------------------------------
        $this->usarSessao($sessaoBruno);
        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Garrotes', 'animal_ids' => $garrotes, 'chave_idempotencia' => 'j4a-lote'])->assertCreated())
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], '6.0 o lote Garrotes');
        $lote = (int) DB::table('lotes')->where('nome', 'Garrotes')->value('id');
        Efeitos::de(fn () => $this->acao('/api/pesagens', [
            'modo' => 'curral', 'lote_id' => null, 'data' => '2026-12-12', 'chave_idempotencia' => 'j4a-pesagem-curral',
            'pesagens' => [['animal_id' => $garrotes[0], 'peso' => 335.5], ['animal_id' => $garrotes[1], 'peso' => 351], ['animal_id' => $garrotes[2], 'peso' => 366.25]],
        ])->assertCreated())->exatamente(['pesagens' => 3, 'sessoes_pesagem' => 1], array_fill(0, 3, 'pesagem_registrada'), '6.1 a pesagem no curral');
        Efeitos::de(fn () => $this->acao('/api/pesagens', [
            'modo' => 'media', 'lote_id' => $lote, 'data' => '2026-12-13', 'peso_total' => 1700, 'quantidade' => 5, 'chave_idempotencia' => 'j4a-pesagem-media',
        ])->assertCreated())->exatamente(['pesagens' => 5, 'sessoes_pesagem' => 1], array_fill(0, 5, 'pesagem_registrada'), '6.2 o lote pela média');
        $ficha = $this->ler("/api/animais/{$garrotes[0]}")->assertOk()->json();
        $this->assertSame(['2026-12-13', '2026-12-12', '2026-12-02'], array_column($ficha['pesos'], 'dia'));
        $this->assertSame([4.5, 5.55, null], array_column($ficha['pesos'], 'ganho'), 'a ficha mostra o ganho por dia: (335,5 - 280) / 10 dias = 5,55');
        $this->assertSame([true, false, false], array_column($ficha['pesos'], 'ganho_media'), 'o ganho que usa uma média sai marcado');
        $this->assertSame([true, false], [$ficha['pesos'][2]['na_chegada'], $ficha['pesos'][1]['na_chegada']]);

        // ---- 7 Bruno divide o lote Garrotes: 2 vão para "Garrotes pesados" ----------------------
        $pesados = [$garrotes[3], $garrotes[4]];
        Efeitos::de(fn () => $this->acao("/api/lotes/{$lote}/dividir", ['nome' => 'Garrotes pesados', 'animal_ids' => $pesados, 'chave_idempotencia' => 'j4a-dividir'])->assertCreated())
            ->exatamente(['lote_historico' => 2, 'lote_operacoes' => 1, 'lotes' => 1], ['lote_dividido'], '7 dividir o lote');
        $lotePesados = (int) DB::table('lotes')->where('nome', 'Garrotes pesados')->value('id');
        $this->assertSame([$lotePesados, $lotePesados], DB::table('animais')->whereIn('id', $pesados)->orderBy('id')->pluck('lote_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(3, DB::table('animais')->where('lote_id', $lote)->count());

        // ---- 8 Ana cadastra o arame em bolas, usa 650 m e converte 12 frascos de vacina em 600 doses --
        $this->usarSessao($sessaoAna);
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Casa Agropecuária Planalto', 'chave_idempotencia' => 'j4a-forn-insumo'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '8.0 o fornecedor dos insumos');
        $fornecedorInsumo = (int) DB::table('fornecedores')->where('nome', 'Casa Agropecuária Planalto')->value('id');
        $efeitosCompraInsumo = ['compra_insumo_itens' => 1, 'compras_insumo' => 1, 'formas_pagamento' => 1, 'insumos' => 1, 'obrigacoes_financeiras' => 1];
        Efeitos::de(fn () => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornecedorInsumo, 'data_compra' => '2026-12-08 10:00:00', 'chave_idempotencia' => 'j4a-arame',
            'itens' => [['insumo_novo' => ['nome' => 'Arame ovalado 16x14', 'unidade' => 'm', 'embalagem' => 'bola', 'embalagem_plural' => 'bolas', 'quantidade_por_embalagem' => 1000], 'quantidade_embalagens' => 10, 'preco_embalagem' => 620.00]],
        ])->assertCreated())->exatamente($efeitosCompraInsumo, ['forma_pagamento_liquidada', 'compra_insumo_concluida'], '8.1 a compra de 10 bolas de arame');
        $arame = DB::table('insumos')->where('nome', 'Arame ovalado 16x14')->first();
        $this->assertSame([10000.0, 'm', 'bola'], [(float) $arame->quantidade, $arame->unidade, $arame->embalagem]);
        $this->assertSame('6200.00', $this->d(DB::table('compras_insumo')->value('valor_total')));
        Efeitos::de(fn () => $this->acao("/api/insumos/{$arame->id}/usos", ['data' => '2026-12-09', 'quantidade' => 650, 'unidade' => 'm', 'finalidade' => 'Cerca do Piquete Maternidade', 'chave_idempotencia' => 'j4a-uso-arame'])->assertCreated())
            ->exatamente(['consumos_insumo' => 1], ['consumo_insumo_registrado'], '8.2 usar 650 m do arame');
        $this->assertSame(9350.0, (float) DB::table('insumos')->where('id', $arame->id)->value('quantidade'));
        Efeitos::de(fn () => $this->acao('/api/compras-insumo', [
            'fornecedor_id' => $fornecedorInsumo, 'data_compra' => '2026-12-08 11:00:00', 'chave_idempotencia' => 'j4a-vacina',
            'itens' => [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 95.30]],
        ])->assertCreated())->exatamente($efeitosCompraInsumo, ['forma_pagamento_liquidada', 'compra_insumo_concluida'], '8.3 a compra de 12 frascos de vacina');
        $vacina = (int) DB::table('insumos')->where('nome', 'Vacina contra aftosa')->value('id');
        Efeitos::de(fn () => $this->acao("/api/insumos/{$vacina}/conversao", [
            'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 50, 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => 'j4a-conversao',
        ])->assertCreated())->exatamente(['conversoes_insumo' => 1], ['insumo_convertido'], '8.4 converter 12 frascos em 600 doses');
        $this->assertSame([600.0, 'dose'], [(float) DB::table('insumos')->where('id', $vacina)->value('quantidade'), DB::table('insumos')->where('id', $vacina)->value('unidade')]);

        // ---- 9 um raio mata uma vaca; um garrote some e volta ---------------------------------------
        $vacaDoRaio = $vacas[2];
        Efeitos::de(fn () => $this->acao('/api/mortes', ['tipo' => 'morte', 'causa' => 'raio', 'animal_ids' => [$vacaDoRaio], 'data' => '2026-12-09', 'chave_idempotencia' => 'j4a-morte'])->assertCreated())
            ->exatamente(['mortes' => 1], ['morte_registrada'], '9.1 a vaca morta pelo raio');
        $this->assertSame('morto', DB::table('animais')->where('id', $vacaDoRaio)->value('status'));
        $recusaMorte = Efeitos::de(fn () => $this->acao('/api/mortes', ['tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$vacaDoRaio], 'data' => '2026-12-09', 'chave_idempotencia' => 'j4a-morte-2'])->assertStatus(422));
        $recusaMorte->nadaNovo('9.1 a segunda morte da mesma vaca é recusada');
        $this->assertSame('Um ou mais animais pedidos não pertencem a esta Fazenda ou já não estão ativos — nenhum efeito parcial aplicado.', $recusaMorte->retorno->json('mensagem'));
        $sumido = $garrotes[1];
        Efeitos::de(fn () => $this->acao('/api/mortes', ['tipo' => 'sumico', 'causa' => 'desaparecido', 'animal_ids' => [$sumido], 'data' => '2026-12-13', 'chave_idempotencia' => 'j4a-sumico'])->assertCreated())
            ->exatamente(['mortes' => 1], ['morte_registrada'], '9.2 o garrote some');
        $this->assertSame('sumido', DB::table('animais')->where('id', $sumido)->value('status'));
        Efeitos::de(fn () => $this->acao("/api/animais/{$sumido}/volta", ['data' => '2026-12-14', 'chave_idempotencia' => 'j4a-volta'])->assertCreated())
            ->exatamente(['voltas_ao_rebanho' => 1], ['animal_voltou'], '9.3 o garrote volta');
        $this->assertSame('ativo', DB::table('animais')->where('id', $sumido)->value('status'));

        // ---- 10 Ana troca 2 garrotes por um touro, num acordo de R$ 5.900,00, sem dinheiro -----------
        Efeitos::de(fn () => $this->acao('/api/trocas', [
            'contraparte' => 'Fazenda Rio Claro', 'data' => '2026-12-13', 'animal_ids' => $pesados, 'valor_combinado' => 5900.00,
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Brahman']], 'chave_idempotencia' => 'j4a-troca',
        ])->assertCreated())->exatamente(['animais' => 1, 'trocas_animais' => 1], ['troca_registrada'], '10 a troca dos 2 garrotes por um touro');
        $touro = (int) DB::table('animais')->where('raca', 'Brahman')->value('id');
        $this->assertSame(['5900.00', 'ativo'], [$this->d(DB::table('animais')->where('id', $touro)->value('custo_aquisicao')), DB::table('animais')->where('id', $touro)->value('status')]);
        $this->assertSame(['trocado'], DB::table('animais')->whereIn('id', $pesados)->pluck('status')->unique()->values()->all());
        $this->assertSame(0, DB::table('obrigacoes_financeiras')->where('valor', 5900)->count(), 'a troca não cria conta nenhuma');

        // ---- 11 Ana transfere 3 novilhas, uma delas do lote, para a Santa Luzia ----------------------
        // O valor de desmama do macho sobe para R$ 2.100,00: o garrote desmamado agora (machos[1]) custa diferente do desmamado no passo 4 (R$ 1.950,00)
        // e do que não desmamou (custo zero): os 3 que saem na separação do passo 12 têm custos diferentes entre si (R3).
        Efeitos::de(fn () => $this->chamar('PUT', '/api/configuracoes/desmama', [
            'fazenda_id' => $boa, 'valor_macho' => 2100.00, 'valor_femea' => 1780.00, 'chave_idempotencia' => 'j4a-desmama-valor-2',
        ])->assertOk())->exatamente(['configuracao_fazenda_historico' => 1], ['configuracao_fazenda_alterada'], '11.0 o valor de desmama do macho sobe para R$ 2.100,00');
        $this->usarSessao($sessaoBruno);
        Efeitos::de(fn () => $this->acao('/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => [$machos[1], $femeas[2], $femeas[3]], 'data' => '2026-12-11', 'chave_idempotencia' => 'j4a-desmama-2'])->assertCreated())
            ->exatamente(['desmamas' => 1], ['desmama_registrada'], '11.0 um garrote e mais duas novilhas desmamadas');
        $this->assertSame(['2100.00', '1780.00', '1780.00'], DB::table('animais')->whereIn('id', [$machos[1], $femeas[2], $femeas[3]])->orderBy('id')->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->all(), '11.0 o garrote leva o valor novo; as novilhas, o das fêmeas');
        $this->usarSessao($sessaoAna);
        Efeitos::de(fn () => $this->acao('/api/lotes', ['nome' => 'Novilhas', 'animal_ids' => [$femeas[1]], 'chave_idempotencia' => 'j4a-lote-novilhas'])->assertCreated())
            ->exatamente(['lote_historico' => 1, 'lotes' => 1], ['lote_criado'], '11.0 o lote das novilhas');
        $novilhas = [$femeas[1], $femeas[2], $femeas[3]];
        $transferencia = Efeitos::de(fn () => $this->acao('/api/transferencias', ['fazenda_destino_id' => $luzia, 'animal_ids' => $novilhas, 'data' => '2026-12-14', 'chave_idempotencia' => 'j4a-transferencia'])->assertCreated());
        $transferencia->exatamente(['animais' => 3, 'lote_historico' => 1, 'transferencia_animal' => 3, 'transferencias_fazenda' => 1], ['lote_animais_transferidos', 'transferencia_enviada', 'transferencia_recebida'], '11 a transferência das 3 novilhas');
        $this->assertSame(['transferido'], DB::table('animais')->whereIn('id', $novilhas)->pluck('status')->unique()->values()->all());
        $chegaram = DB::table('animais')->where('fazenda_id', $luzia)->orderBy('id')->get();
        $this->assertCount(3, $chegaram);
        $this->assertSame(['ativo'], $chegaram->pluck('status')->unique()->values()->all());
        $this->assertSame(['1780.00', '1780.00', '1780.00'], $chegaram->pluck('custo_aquisicao')->map(fn ($v) => $this->d($v))->all(), 'o custo vai junto');
        $this->assertSame([null, null, null], $chegaram->pluck('lote_id')->all(), 'no destino ninguém fica em lote');
        $this->assertSame(0, DB::table('animais')->where('lote_id', DB::table('lotes')->where('nome', 'Novilhas')->value('id'))->where('status', 'ativo')->count(), 'a do lote saiu do lote');
        $fichaDestino = $this->ler('/api/animais/'.$chegaram[0]->id, ['fazenda_id' => $luzia])->assertOk()->json('animal');
        $this->assertSame("Veio da Fazenda Boa Esperança em 14/12/2026, onde era a novilha nº {$novilhas[0]}.", $fichaDestino['veio_da']['frase']);

        // ---- 12 Bruno separa 4 animais por R$ 11.000,00 e conclui com 3 e R$ 8.400,00, na data escolhida (pacote 5) ------------
        $this->usarSessao($sessaoBruno);
        $separados = [$machos[0], $machos[1], $machos[2], $machos[3]];
        $sep = Efeitos::de(fn () => $this->acao('/api/separacoes-venda', [
            'animal_ids' => $separados, 'valor_total' => 11000.00, 'data' => '2026-12-10', 'comprador' => 'Frigorífico Rio Verde', 'chave_idempotencia' => 'j4a-separacao',
        ])->assertCreated()->assertJsonPath('separacao.status', 'aberta'));
        $sep->exatamente(['separacoes_venda' => 1], ['separacao_venda_registrada'], '12.1 separar os 4 animais');
        $separacao = (int) DB::table('separacoes_venda')->value('id');
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', $separados)->pluck('status')->unique()->values()->all(), 'separar não tira ninguém do rebanho');
        Efeitos::de(fn () => $this->acao('/api/separacoes-venda', [
            'animal_ids' => $separados, 'valor_total' => 11000.00, 'data' => '2026-12-10', 'comprador' => 'Frigorífico Rio Verde', 'chave_idempotencia' => 'j4a-separacao',
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('12.1 reenvio da separação');
        $quemSaiu = [$machos[0], $machos[1], $machos[2]];
        $antesDaSeparacao = Efeitos::de(fn () => $this->chamar('POST', "/api/separacoes-venda/{$separacao}/concluir", [
            'fazenda_id' => $boa, 'data' => '2026-12-09', 'animal_ids' => $quemSaiu, 'valor_final' => 8400.00, 'chave_idempotencia' => 'j4a-separacao-dia-ruim',
        ])->assertStatus(422));
        $antesDaSeparacao->nadaNovo('12.2 o dia de saída antes da separação é recusado');
        $this->assertSame('A data não pode ser antes da separação (10/12/2026).', $antesDaSeparacao->retorno->json('mensagem'));
        $conclusao = Efeitos::de(fn () => $this->chamar('POST', "/api/separacoes-venda/{$separacao}/concluir", [
            'fazenda_id' => $boa, 'data' => '2026-12-11', 'animal_ids' => $quemSaiu, 'valor_final' => 8400.00, 'chave_idempotencia' => 'j4a-separacao-concluir',
        ])->assertOk()->assertJsonPath('separacao.status', 'concluida'));
        $conclusao->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 3, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida', 'separacao_venda_concluida'], '12.2 concluir a separação com 3 animais e R$ 8.400,00');
        $sepLinha = DB::table('separacoes_venda')->where('id', $separacao)->first();
        $this->assertSame(['concluida', '8400.00', '11000.00'], [$sepLinha->status, $this->d($sepLinha->valor_final), $this->d($sepLinha->valor_total)], 'o combinado fica como estava');
        $vendaSep = DB::table('vendas')->where('id', $sepLinha->venda_id)->first();
        $this->assertSame(['8400.00', '2026-12-11'], [$this->d($vendaSep->valor_bruto), substr((string) $vendaSep->data_venda, 0, 10)], 'a venda nasce com o valor final e o dia escolhido');
        // O CPV da separação: o custo de cada um dos 3 (R$ 1.950,00, R$ 2.100,00 e zero, todos diferentes) sai do rebanho e fica gravado na venda.
        $custosDaSeparacao = DB::table('venda_animal')->where('venda_id', $vendaSep->id)->pluck('custo', 'animal_id')->map(fn ($v) => $this->d($v))->all();
        $this->assertSame(['1950.00', '2100.00', '0.00'], [$custosDaSeparacao[$machos[0]], $custosDaSeparacao[$machos[1]], $custosDaSeparacao[$machos[2]]], 'cada animal que sai leva o próprio custo');
        $this->assertSame('4050.00', $this->d($vendaSep->cpv), 'o CPV da separação é a soma dos 3 custos (1.950,00 + 2.100,00 + 0,00)');
        $this->assertSame('4350.00', $this->d($vendaSep->receita_liquida + $vendaSep->deducao_fiscal), 'receita líquida + dedução = 8.400,00 - CPV 4.050,00');
        $this->assertSame(['vendido'], DB::table('animais')->whereIn('id', $quemSaiu)->pluck('status')->unique()->values()->all());
        $this->assertSame(['2026-12-11'], DB::table('animais')->whereIn('id', $quemSaiu)->pluck('data_saida')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all());
        $this->assertSame(['ativo', null], [DB::table('animais')->where('id', $machos[3])->value('status'), DB::table('animais')->where('id', $machos[3])->value('data_saida')], 'o quarto volta a ficar livre');
        Efeitos::de(fn () => $this->chamar('POST', "/api/separacoes-venda/{$separacao}/concluir", [
            'fazenda_id' => $boa, 'data' => '2026-12-11', 'animal_ids' => $quemSaiu, 'valor_final' => 8100.00, 'chave_idempotencia' => 'j4a-separacao-concluir-2',
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('12.3 concluir a já concluída não grava de novo');

        // ---- 13 Bruno emite uma GTA de 2 bois, conclui com "Concluída em" e corrige o valor (R$ 1.180,00 a menos) (pacote 5) -----
        $bois = [$garrotes[0], $garrotes[2]];
        $emitida = Efeitos::de(fn () => $this->acao('/api/gtas', [
            'animal_ids' => $bois, 'destino' => 'Frigorífico Pantanal', 'valor_bruto' => 7900.00, 'data_emissao' => '2026-12-12', 'chave_idempotencia' => 'j4a-gta',
        ])->assertCreated()->assertJsonPath('gta.status', 'emitida'));
        $emitida->exatamente(['gtas' => 1], ['gta_emitida'], '13.1 emitir a GTA de 2 bois');
        $gta = (int) DB::table('gtas')->value('id');
        $this->assertSame(['ativo'], DB::table('animais')->whereIn('id', $bois)->pluck('status')->unique()->values()->all(), 'emitir não tira ninguém do rebanho');
        $gtaConcluida = Efeitos::de(fn () => $this->chamar('POST', "/api/gtas/{$gta}/concluir", ['fazenda_id' => $boa, 'data' => '2026-12-13', 'chave_idempotencia' => 'j4a-gta-concluir'])
            ->assertOk()->assertJsonPath('gta.status', 'concluida'));
        $gtaConcluida->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 2, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida', 'gta_concluida'], '13.2 concluir a GTA em 13/12/2026');
        $vendaGta = DB::table('vendas')->where('id', DB::table('gtas')->where('id', $gta)->value('venda_id'))->first();
        $this->assertSame(['7900.00', '2026-12-13'], [$this->d($vendaGta->valor_bruto), substr((string) $vendaGta->data_venda, 0, 10)], 'a venda leva o dia da conclusão');
        $this->assertSame(['vendido', '2026-12-13'], [DB::table('animais')->where('id', $bois[0])->value('status'), substr((string) DB::table('animais')->where('id', $bois[0])->value('data_saida'), 0, 10)]);
        $corrigida = Efeitos::de(fn () => $this->acao("/api/vendas/{$vendaGta->id}/corrigir", ['novos_animal_ids' => $bois, 'novo_valor_bruto' => 6720.00, 'chave_idempotencia' => 'j4a-gta-corrige'])->assertOk());
        $corrigida->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 2, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_corrigida'], '13.3 corrigir');
        $this->assertSame('6720.00', $this->d($corrigida->retorno->json('venda.valor_bruto')), 'R$ 7.900,00 - R$ 1.180,00');

        // ---- 15 uma vaca em protocolo é vendida ---------------------------------------------------------
        $vacaDoProtocolo = $vacas[1];
        $inicio = Efeitos::de(fn () => $this->acao('/api/protocolos-reprodutivos', ['animal_ids' => [$vacaDoProtocolo], 'data_inicio' => '2026-12-10', 'chave_idempotencia' => 'j4a-protocolo'])->assertCreated());
        $inicio->exatamente(['etapas_protocolo' => 3, 'protocolos_reprodutivos' => 1], ['protocolo_reprodutivo_iniciado'], '15.1 o protocolo da vaca');
        $protocolo = (int) DB::table('protocolos_reprodutivos')->value('id');
        Efeitos::de(fn () => $this->chamar('POST', "/api/protocolos-reprodutivos/{$protocolo}/etapas", ['fazenda_id' => $boa, 'tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-11'])->assertOk())
            ->exatamente([], ['etapa_protocolo_cumprida'], '15.2 a primeira etapa');
        $venda = Efeitos::de(fn () => $this->acao('/api/vendas', ['animal_ids' => [$vacaDoProtocolo], 'valor_bruto' => 5120.00, 'data_venda' => '2026-12-12 10:00:00', 'chave_idempotencia' => 'j4a-venda-protocolo'])->assertCreated());
        $venda->exatamente(['formas_pagamento' => 1, 'lancamentos_fiscais' => 1, 'obrigacoes_financeiras' => 1, 'venda_animal' => 1, 'vendas' => 1], ['forma_pagamento_liquidada', 'venda_concluida'], '15.3 a venda da vaca do protocolo');
        $vendaProtocolo = (int) $venda->retorno->json('venda.id');
        $this->assertSame('4300.00', $this->d(DB::table('vendas')->where('id', $vendaProtocolo)->value('cpv')), 'o CPV é o valor declarado do rebanho existente');
        $etapas = DB::table('etapas_protocolo')->orderBy('id')->get();
        $this->assertSame(['implante', 'prostaglandina', 'retirada_ia'], $etapas->pluck('tipo')->all());
        $this->assertSame([null, null, '2026-12-12'], $etapas->pluck('nao_feita_em')->all(), 'só a etapa que faltava fica "não feita"');
        $this->assertSame(['venda', $vendaProtocolo], [$etapas[2]->saida_tipo, (int) $etapas[2]->saida_id]);
        $this->assertSame('2026-12-12', DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'), 'o protocolo fica interrompido');
        $lista = $this->ler('/api/protocolos-reprodutivos')->assertOk()->json('protocolos.0');
        $this->assertSame([null, null, "não feita: a vaca nº {$vacaDoProtocolo} saiu do rebanho em 12/12/2026"], array_column($lista['etapas'], 'nao_feita'));
        $recusa = Efeitos::de(fn () => $this->chamar('POST', "/api/protocolos-reprodutivos/{$protocolo}/etapas", ['fazenda_id' => $boa, 'tipo_etapa' => 'retirada_ia', 'data_realizada' => '2026-12-13'])->assertStatus(422));
        $recusa->nadaNovo('15.4 a etapa que faltava é recusada com data depois da saída (até o dia dela se marca: QL4)');
        $this->assertSame("A vaca nº {$vacaDoProtocolo} saiu do rebanho em 12/12/2026. A data não pode ser depois disso.", $recusa->retorno->json('mensagem'));

        // ---- 17 Ana arrenda o pasto de João Pereira: R$ 2.250,00 por mês, 24 parcelas -------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'João Pereira', 'chave_idempotencia' => 'j4a-forn-joao'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '17.0 João Pereira');
        $joao = (int) DB::table('fornecedores')->where('nome', 'João Pereira')->value('id');
        $contratoJoao = Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $joao, 'valor_parcela' => 2250.00, 'periodicidade' => 'mensal', 'data_inicio' => '2026-01-01', 'data_fim' => '2027-12-31',
            'primeiro_vencimento' => '2026-01-10', 'chave_idempotencia' => 'j4a-arrend-joao',
        ])->assertCreated());
        $contratoJoao->exatamente(['arrendamentos' => 1, 'formas_pagamento' => 24, 'obrigacoes_financeiras' => 24, 'parcelas_arrendamento' => 24], ['arrendamento_registrado'], '17 o arrendamento de João Pereira');
        Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $joao, 'valor_parcela' => 2250.00, 'periodicidade' => 'mensal', 'data_inicio' => '2026-01-01', 'data_fim' => '2027-12-31',
            'primeiro_vencimento' => '2026-01-10', 'chave_idempotencia' => 'j4a-arrend-joao',
        ])->assertOk()->assertJsonPath('reenvio_detectado', true))->nadaNovo('17 reenvio do arrendamento');
        $recusaFim = Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $joao, 'valor_parcela' => 2250.00, 'periodicidade' => 'mensal', 'data_inicio' => '2026-01-01', 'data_fim' => '2027-06-15',
            'chave_idempotencia' => 'j4a-arrend-fim-torto',
        ])->assertStatus(422));
        $recusaFim->nadaNovo('17 o fim que não fecha meses inteiros é recusado');
        $this->assertSame('Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 31/05/2027 (17 meses) ou em 30/06/2027 (18 meses).', $recusaFim->retorno->json('mensagem'));
        $arrJoao = (int) DB::table('arrendamentos')->where('fornecedor_id', $joao)->value('id');
        $pendentes = fn (): array => collect($this->ler('/api/formas-pagamento')->assertOk()->json('formas_pagamento'))->whereNull('pago_em')->whereNull('cancelada_em')->values()->all();
        $doJoao = $pendentes();
        $this->assertCount(24, $doJoao);
        $this->assertSame(array_map(fn ($k) => "Parcela {$k} de 24", range(1, 24)), array_column($doJoao, 'nome'));
        $this->assertSame(['arrendamento'], array_values(array_unique(array_map(fn ($f) => $f['origem']['tipo'], $doJoao))));
        $this->assertSame(['João Pereira'], array_values(array_unique(array_map(fn ($f) => $f['origem']['outra_parte'], $doJoao))));
        $this->assertSame(['2026-01-10', '2026-02-10', '2027-12-10'], [substr($doJoao[0]['vencimento'], 0, 10), substr($doJoao[1]['vencimento'], 0, 10), substr($doJoao[23]['vencimento'], 0, 10)]);
        $this->assertSame(['2250.00'], array_values(array_unique(array_column($doJoao, 'valor'))));
        $this->assertSame(54000.0, (float) DB::table('arrendamentos')->where('id', $arrJoao)->value('valor_total'));
        $aviso = fn (): array => collect($this->ler('/api/painel')->assertOk()->json('avisos'))->firstWhere('tipo', 'contas_pendentes');
        $this->assertSame([24, 12], [$aviso()['quantidade'], $aviso()['vencidas']], 'o Painel conta as 24 pendentes, 12 já vencidas em 14/12/2026');
        $this->assertSame(0, DB::table('lancamentos')->count(), 'arrendar não move a Carteira');

        // ---- 18 Ana lança o contrato antigo de Maria Souza: só nascem as parcelas que faltam --------------------
        Efeitos::de(fn () => $this->acao('/api/fornecedores', ['nome' => 'Maria Souza', 'chave_idempotencia' => 'j4a-forn-maria'])->assertCreated())
            ->exatamente(['fornecedores' => 1], ['fornecedor_cadastrado'], '18.0 Maria Souza');
        $maria = (int) DB::table('fornecedores')->where('nome', 'Maria Souza')->value('id');
        $recusaAntes = Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $maria, 'valor_parcela' => 1380.00, 'periodicidade' => 'mensal', 'data_inicio' => '2024-12-01', 'data_fim' => '2027-11-30',
            'parcelas_antes' => 25, 'chave_idempotencia' => 'j4a-arrend-maria-25',
        ])->assertStatus(422));
        $recusaAntes->nadaNovo('18 mais parcelas pagas antes do que venceram é recusado');
        $this->assertSame('Só 24 parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo 24.', $recusaAntes->retorno->json('mensagem'));
        Efeitos::de(fn () => $this->acao('/api/arrendamentos', [
            'fornecedor_id' => $maria, 'valor_parcela' => 1380.00, 'periodicidade' => 'mensal', 'data_inicio' => '2024-12-01', 'data_fim' => '2027-11-30',
            'parcelas_antes' => 24, 'chave_idempotencia' => 'j4a-arrend-maria',
        ])->assertCreated())->exatamente(['arrendamentos' => 1, 'formas_pagamento' => 12, 'obrigacoes_financeiras' => 12, 'parcelas_arrendamento' => 12], ['arrendamento_registrado'], '18 o contrato antigo de Maria Souza');
        $arrMaria = DB::table('arrendamentos')->where('fornecedor_id', $maria)->first();
        $this->assertSame([36, 24], [(int) $arrMaria->numero_parcelas, (int) $arrMaria->parcelas_antes]);
        $deMaria = collect($pendentes())->filter(fn ($f) => $f['origem']['outra_parte'] === 'Maria Souza')->values();
        $this->assertSame(array_map(fn ($k) => "Parcela {$k} de 36", range(25, 36)), $deMaria->pluck('nome')->all(), 'nascem só as que faltam, da 25 à 36');
        $this->assertSame('2027-01-01', substr($deMaria[0]['vencimento'], 0, 10));
        $this->assertSame(0, DB::table('lancamentos')->count(), 'as pagas antes do Bovino não mexem na Carteira');
        $this->assertSame([36, 12], [$aviso()['quantidade'], $aviso()['vencidas']], 'as 12 de Maria vencem depois de hoje');

        // ---- 14 Ana paga uma parcela com o "Pago em" escolhido (no lugar da "2ª parcela de uma compra", ver o docblock) ----
        $segunda = $doJoao[1]['id'];
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$segunda}/liquidar", ['pago_em' => '2026-12-03'])->assertOk()->assertJsonPath('ja_liquidada', false))
            ->exatamente([], ['forma_pagamento_liquidada'], '14 pagar a 2ª parcela com "Pago em"');
        $this->assertSame('2026-12-03', substr((string) DB::table('formas_pagamento')->where('id', $segunda)->value('pago_em'), 0, 10));
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$segunda}/liquidar", ['pago_em' => '2026-12-04'])->assertOk()->assertJsonPath('ja_liquidada', true))
            ->nadaNovo('14 pagar de novo não muda nada');
        $recusaFutura = Efeitos::de(fn () => $this->chamar('POST', '/api/formas-pagamento/'.$doJoao[2]['id'].'/liquidar', ['pago_em' => '2026-12-20'])->assertStatus(422));
        $recusaFutura->nadaNovo('14 o "Pago em" no futuro é recusado');
        $this->assertSame('A data não pode ser depois de hoje.', $recusaFutura->retorno->json('mensagem'));
        $this->assertSame('2026-12-03', substr((string) DB::table('formas_pagamento')->where('id', $segunda)->value('pago_em'), 0, 10));

        // ---- 19 Bruno paga a 1ª parcela de João Pereira com o "Pago em" escolhido ----------------------------------
        $this->usarSessao($sessaoBruno);
        $primeira = $doJoao[0]['id'];
        Efeitos::de(fn () => $this->chamar('POST', "/api/formas-pagamento/{$primeira}/liquidar", ['pago_em' => '2026-12-08'])->assertOk())
            ->exatamente([], ['forma_pagamento_liquidada'], '19 Bruno paga a 1ª parcela');
        $this->assertSame([34, 10], [$aviso()['quantidade'], $aviso()['vencidas']], 'o Painel tem duas contas pendentes a menos (a 14 e a 19)');
        $this->usarSessao($sessaoAna);

        // ---- 16 Ana desliga um funcionário com "Desligado em" (pacote 6) ------------------------------------------------
        Efeitos::de(fn () => $this->acao('/api/funcionarios', [
            'nome' => 'Joaquim Peão', 'cargo' => 'Peão', 'salario' => 2310.00, 'data_contratacao' => '2026-09-10', 'chave_idempotencia' => 'j4a-funcionario',
        ])->assertCreated())->exatamente(['funcionarios' => 1], ['funcionario_contratado'], '16.1 contratar o funcionário');
        $funcionario = (int) DB::table('funcionarios')->value('id');
        $recusaDesligar = Efeitos::de(fn () => $this->chamar('POST', "/api/funcionarios/{$funcionario}/desligar", ['fazenda_id' => $boa, 'data_desligamento' => '2026-09-09'])->assertStatus(422));
        $recusaDesligar->nadaNovo('16.2 desligar antes da contratação é recusado');
        $this->assertSame('A data não pode ser antes da contratação (10/09/2026).', $recusaDesligar->retorno->json('mensagem'));
        Efeitos::de(fn () => $this->chamar('POST', "/api/funcionarios/{$funcionario}/desligar", ['fazenda_id' => $boa, 'data_desligamento' => '2026-12-05'])->assertOk())
            ->exatamente([], ['funcionario_desligado'], '16.3 desligar em 05/12/2026');
        $this->assertSame(['desligado', '2026-12-05 00:00:00'], [DB::table('funcionarios')->where('id', $funcionario)->value('status'), (string) DB::table('funcionarios')->where('id', $funcionario)->value('data_desligamento')]);
        $this->assertSame(['em' => '2026-12-05', 'por' => 'Ana Ribeiro'], $this->ler('/api/funcionarios')->assertOk()->json('funcionarios.0.desligado'), 'a leitura diz o dia e quem desligou');
        Efeitos::de(fn () => $this->chamar('POST', "/api/funcionarios/{$funcionario}/desligar", ['fazenda_id' => $boa, 'data_desligamento' => '2026-12-06'])->assertOk())
            ->nadaNovo('16.4 desligar de novo não muda o dia');
        $this->assertSame('2026-12-05 00:00:00', (string) DB::table('funcionarios')->where('id', $funcionario)->value('data_desligamento'));

        // ---- 20 a Carteira, depois do worker: só o dinheiro que se moveu --------------------------------------------
        $this->assertSame(0, DB::table('lancamentos')->count(), 'antes do worker nada chega na Carteira');
        Efeitos::de(fn () => $this->processarTodosOsEventos())->exatamente(['contas' => 1, 'lancamentos' => 9], [], '20 o worker leva as liquidações para a Carteira');
        $this->assertSame(0, DB::table('eventos_dominio')->where('status_consequencia', '!=', 'concluido')->count(), 'todo evento processado');
        $lanc = DB::table('lancamentos')->orderBy('id')->get();
        $this->assertSame(['saida', 'saida', 'saida', 'entrada', 'entrada', 'saida', 'entrada', 'saida', 'saida'], $lanc->pluck('tipo')->all());
        $this->assertSame(['14250.00', '6200.00', '1143.60', '8400.00', '7900.00', '1180.00', '5120.00', '2250.00', '2250.00'], $lanc->pluck('valor')->map(fn ($v) => $this->d($v))->all());
        $this->assertSame(['2026-12-02', '2026-12-08', '2026-12-08', '2026-12-11', '2026-12-13', '2026-12-13', '2026-12-12', '2026-12-03', '2026-12-08'], $lanc->map(fn ($l) => substr($l->data_lancamento, 0, 10))->all(), 'cada lançamento no dia do "Pago em" escolhido');
        $this->assertSame(['automatico'], $lanc->pluck('origem')->unique()->values()->all());
        $this->assertSame('-5853.60', $this->d($lanc->sum(fn ($l) => $l->tipo === 'entrada' ? (float) $l->valor : -(float) $l->valor)), '(8.400,00 + 7.900,00 + 5.120,00) - (14.250,00 + 6.200,00 + 1.143,60 + 1.180,00 + 2 x 2.250,00): a GTA, depois de corrigida, vale 6.720,00');
        // As 12 parcelas de Maria Souza pagas antes do Bovino e as 34 pendentes não aparecem na Carteira.
        $pagos = $this->ler('/api/pagos-e-recebidos')->assertOk()->json();
        $this->assertSame(['26093.60', '20240.00'], [$pagos['total_pago'], $pagos['total_recebido']]);
        $this->assertSame('-5853.60', $this->d((float) $pagos['total_recebido'] - (float) $pagos['total_pago']), 'igual ao saldo da Carteira');
        $this->assertCount(8, $pagos['itens']);
        $this->assertSame(2, collect($pagos['itens'])->filter(fn ($i) => $i['origem']['tipo'] === 'arrendamento')->count(), 'as duas parcelas pagas aparecem; as pagas antes do Bovino e as pendentes não');

        // ---- 21 o estado final do rebanho da Boa Esperança --------------------------------------------------------
        $porStatus = DB::table('animais')->where('fazenda_id', $boa)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        ksort($porStatus);
        $this->assertSame(['ativo' => 7, 'morto' => 1, 'transferido' => 3, 'trocado' => 2, 'vendido' => 6], $porStatus);
        $this->assertSame(3, DB::table('animais')->where('fazenda_id', $luzia)->where('status', 'ativo')->count());
        $this->assertEquals(['a_sexar' => 0, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $this->ler('/api/animais')->assertOk()->json('pendencias'));
    }
}
