<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\Desfazer;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Services\MorteService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\PresencaNoRebanho;
use App\Support\Rebanho\SaidaDoRebanho;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\TestCase;

/**
 * E4-A1.06: as peças comuns do pacote 1, uma a uma, sem depender de rota nem de serviço de desfazer:
 * o modelo `Desfazer`, a `RecusaPorFato` (422 com o fato), o status `desfeito` do `Animal`, o
 * `FatoQueSegura`, a `PresencaNoRebanho`, a `SaidaDoRebanho`, a `desfazer_id` da obrigação, o
 * `scopePendentes` e os leitores do animal desfeito. Valores e datas diferentes entre si (R3).
 */
class PecasComunsDoDesfazerTest extends TestCase
{
    use PreparaCompraDesfazivel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function animal(string $status = 'ativo', array $extra = []): Animal
    {
        return Animal::create($extra + ['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 2100 + Animal::count() * 37, 'status' => $status, 'sexo' => 'femea', 'categoria' => 'adulto']);
    }

    // ---- o modelo Desfazer ----------------------------------------------------------------------

    public function test_o_desfazer_nao_se_altera_nem_se_apaga_e_aceita_o_tipo_da_lista(): void
    {
        $c = $this->comprarGarrotes();
        $linha = Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'compra', 'registro_id' => $c['compra'], 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'k-1', 'detalhe' => ['animal_ids' => $c['animais']]]);

        $this->assertSame(['compra', 'pagamento', 'venda', 'evento_saude', 'consumo_insumo', 'nascimento', 'desmama', 'morte', 'reclassificacao_categoria', 'reclassificacao_finalidade', 'transferencia', 'troca', 'marcacao_cio', 'confirmacao_prenhez', 'protocolo_reprodutivo', 'producao_leiteira', 'arrendamento', 'arrendamento_encerramento', 'sessao_pesagem', 'lote_operacao', 'conversao_insumo', 'gta_conclusao', 'gta_cancelamento', 'separacao_cancelamento', 'frete_contratacao', 'idade_informada', 'lancamento_carteira'], Desfazer::TIPOS);
        $this->assertSame($c['animais'], $linha->fresh()->detalhe['animal_ids']);
        $this->assertThrows(fn () => $linha->update(['motivo' => 'outro']), LogicException::class);
        $this->assertThrows(fn () => $linha->delete(), LogicException::class);
    }

    public function test_o_registro_que_nao_existe_e_o_de_outra_fazenda_sao_recusados_em_cada_tipo(): void
    {
        $outra = $this->outraFazendaDoTitular();
        $fornecedorDaOutra = Fornecedor::create(['nome' => 'Casa Planalto', 'fazenda_dona_id' => $outra])->id;
        $compraDaOutra = $this->comprarGarrotes('2026-12-04', 'compra-outra', null, $outra, $fornecedorDaOutra);

        foreach (['compra' => $compraDaOutra['compra'], 'venda' => 987654, 'evento_saude' => 987654, 'pagamento' => 987654, 'consumo_insumo' => 987654] as $tipo => $registro) {
            $this->assertThrows(
                fn () => Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => $tipo, 'registro_id' => $registro, 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => "k-{$tipo}"]),
                LogicException::class
            );
        }
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    // ---- a RecusaPorFato ------------------------------------------------------------------------

    public function test_a_recusa_por_fato_e_422_com_mensagem_e_fato_e_a_comum_so_com_mensagem(): void
    {
        $fato = ['tipo' => 'pesagem', 'id' => 17, 'animal_id' => 41, 'data' => '2026-12-05'];
        Route::middleware('api')->post('/api/_teste/recusa-por-fato', fn () => throw new RecusaPorFato('Não dá para desfazer: teste.', $fato));
        Route::middleware('api')->post('/api/_teste/recusa-comum', fn () => throw new DomainException('Recusa comum.'));

        $this->postJson('/api/_teste/recusa-por-fato')->assertStatus(422)->assertExactJson(['mensagem' => 'Não dá para desfazer: teste.', 'fato' => $fato]);
        $this->postJson('/api/_teste/recusa-comum')->assertStatus(422)->assertExactJson(['mensagem' => 'Recusa comum.']);
    }

    // ---- o status desfeito -----------------------------------------------------------------------

    public function test_o_animal_vai_de_ativo_a_desfeito_e_de_la_nao_sai_nem_muda(): void
    {
        $animal = $this->animal();
        $animal->update(['status' => 'desfeito', 'data_saida' => '2026-12-08']);

        $this->assertThrows(fn () => $animal->fresh()->update(['status' => 'ativo']), LogicException::class);
        $this->assertThrows(fn () => $animal->fresh()->update(['nome' => 'Estrela']), LogicException::class);
        // controle negativo: o ativo muda à vontade
        $outro = $this->animal();
        $outro->update(['nome' => 'Mimosa']);
        $this->assertSame('Mimosa', $outro->fresh()->nome);
    }

    // ---- a obrigação com desfazer_id, o status e o escopo -----------------------------------------

    public function test_a_obrigacao_com_desfazer_id_e_o_9o_membro_a_receber(): void
    {
        $c = $this->comprarGarrotes();
        $desfazer = Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'compra', 'registro_id' => $c['compra'], 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'k-ob']);

        $ok = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'desfazer_id' => $desfazer->id, 'direcao' => 'a_receber', 'valor' => 14250]);
        $this->assertSame($desfazer->id, $ok->desfazer->id);

        $this->assertThrows(fn () => ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'desfazer_id' => $desfazer->id, 'direcao' => 'a_pagar', 'valor' => 10]), LogicException::class);
        $this->assertThrows(fn () => ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'desfazer_id' => $desfazer->id, 'compra_id' => $c['compra'], 'direcao' => 'a_receber', 'valor' => 10]), LogicException::class);
    }

    public function test_a_parcela_cancelada_sai_de_pendentes_e_nao_deixa_a_conta_aberta(): void
    {
        $c = $this->comprarGarrotesParcelados();
        $obrigacao = ObrigacaoFinanceira::findOrFail(DB::table('formas_pagamento')->where('id', $c['parcelas'][0])->value('obrigacao_financeira_id'));
        $this->assertSame('parcial', $obrigacao->status);
        $this->assertSame([$c['parcelas'][1], $c['parcelas'][2]], FormaPagamento::pendentes()->orderBy('id')->pluck('id')->all());

        FormaPagamento::findOrFail($c['parcelas'][1])->update(['cancelada_em' => now()]);
        $this->assertSame([$c['parcelas'][2]], FormaPagamento::pendentes()->pluck('id')->all());
        $this->assertSame('parcial', $obrigacao->fresh()->status, 'ainda falta uma parcela');

        FormaPagamento::findOrFail($c['parcelas'][2])->update(['cancelada_em' => now()]);
        $this->assertSame([], FormaPagamento::pendentes()->pluck('id')->all());
        $this->assertSame('pago', $obrigacao->fresh()->status, 'só restou a paga');

        $soCanceladas = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $c['compra'], 'direcao' => 'a_pagar', 'valor' => 800]);
        FormaPagamento::create(['obrigacao_financeira_id' => $soCanceladas->id, 'nome' => 'P', 'unidade' => 'dinheiro', 'valor' => 800, 'data' => '2026-12-03', 'vencimento' => '2026-12-30', 'cancelada_em' => now()]);
        $this->assertSame('cancelada', $soCanceladas->fresh()->status);
    }

    public function test_o_painel_e_a_lista_de_pendentes_nao_contam_a_parcela_cancelada(): void
    {
        $c = $this->comprarGarrotesParcelados();
        FormaPagamento::findOrFail($c['parcelas'][1])->update(['cancelada_em' => now()]);

        $avisos = $this->auth()->getJson("/api/painel?fazenda_id={$this->fazenda}")->json('avisos');
        $this->assertSame(1, collect($avisos)->firstWhere('tipo', 'contas_pendentes')['quantidade']);
        $pendentes = $this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}&status=pendente")->json('formas_pagamento');
        $this->assertSame([$c['parcelas'][2]], collect($pendentes)->pluck('id')->all());
    }

    public function test_a_diferenca_da_troca_leva_o_numero_do_pagamento_e_so_ela(): void
    {
        $c = $this->comprarGarrotesParcelados();
        $origem = FormaPagamento::findOrFail($c['parcelas'][1]);
        $base = ['obrigacao_financeira_id' => $origem->obrigacao_financeira_id, 'unidade' => 'dinheiro', 'data' => '2026-12-03', 'vencimento' => '2026-12-30'];

        $semDizer = FormaPagamento::create($base + ['nome' => 'Diferença', 'valor' => 310, 'diferenca_de_forma_pagamento_id' => $origem->id]);
        $this->assertSame(1, (int) $semDizer->fresh()->diferenca_do_pagamento, 'sem dizer, vale o pagamento em curso (no mínimo 1)');

        $segunda = FormaPagamento::create($base + ['nome' => 'Diferença 2', 'valor' => 120, 'diferenca_de_forma_pagamento_id' => $origem->id, 'diferenca_do_pagamento' => 2]);
        $this->assertSame(2, (int) $segunda->fresh()->diferenca_do_pagamento);

        $this->assertThrows(fn () => FormaPagamento::create($base + ['nome' => 'Solta', 'valor' => 55, 'diferenca_do_pagamento' => 1]), LogicException::class);
    }

    // ---- os leitores do animal desfeito ------------------------------------------------------------

    public function test_lote_piquete_e_negocio_leem_o_animal_desfeito_como_saida(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes();
        $lugar = $this->porNoLoteENoPiquete($c['animais']);
        DB::table('animais')->whereIn('id', $c['animais'])->update(['status' => 'desfeito', 'data_saida' => '2026-12-08']);

        $lote = $this->auth()->getJson("/api/lotes/{$lugar['lote']}?fazenda_id={$this->fazenda}")->assertOk();
        $lote->assertJsonPath('lote.qtd_animais', 0);
        $this->assertSame([], $lote->json('lote.animais'));
        $this->assertSame($c['animais'], collect($lote->json('lote.sairam_do_rebanho'))->pluck('id')->all());
        $this->assertSame(['desfeito'], collect($lote->json('lote.sairam_do_rebanho'))->pluck('status')->unique()->all());

        $piquete = $this->auth()->getJson("/api/piquetes/{$lugar['piquete']}?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame([], $piquete->json('piquete.animais'));
        $saida = collect($piquete->json('piquete.historico'))->firstWhere('tipo', 'saida_da_fazenda');
        $this->assertSame(['desfeito', 5, '2026-12-08'], [$saida['motivo'], $saida['quantidade'], $saida['data']]);

        $situacoes = collect($this->auth()->getJson("/api/compras/{$c['compra']}?fazenda_id={$this->fazenda}")->json('compra.animais'))->pluck('situacao');
        $this->assertSame(['desfeito'], $situacoes->pluck('tipo')->unique()->all());
        $this->assertSame(['2026-12-08'], $situacoes->pluck('data')->unique()->all());
    }

    // ---- PresencaNoRebanho --------------------------------------------------------------------------

    public function test_a_presenca_recusa_antes_da_entrada_depois_da_saida_e_o_desfeito_e_deixa_passar_o_que_cabe(): void
    {
        $novilha = $this->animal('ativo', ['categoria' => 'jovem', 'data_entrada' => '2026-12-03']);
        $vaca = $this->animal('vendido', ['data_saida' => '2026-12-05']);
        $desfeito = $this->animal('desfeito', ['data_saida' => '2026-12-06', 'sexo' => 'macho', 'categoria' => 'jovem']);
        $antigo = $this->animal();
        $travados = fn (array $ids) => DB::table('animais')->whereIn('id', $ids)->orderBy('id')->get();

        $recusa = function (array $ids, string $dia) use ($travados): string {
            try {
                PresencaNoRebanho::conferir($travados($ids), $dia);
            } catch (DomainException $e) {
                return $e->getMessage();
            }
            $this->fail('devia recusar');
        };

        $this->assertSame("A novilha nº {$novilha->id} chegou à fazenda em 03/12/2026. A data não pode ser antes disso.", $recusa([$novilha->id], '2026-12-02'));
        $this->assertSame("A vaca nº {$vaca->id} saiu do rebanho em 05/12/2026. A data não pode ser depois disso.", $recusa([$vaca->id], '2026-12-06'));
        $this->assertSame("O garrote nº {$desfeito->id} não está no rebanho: a entrada dele foi desfeita em 06/12/2026.", $recusa([$desfeito->id], '2026-12-06'));
        $this->assertStringStartsWith("O garrote nº {$desfeito->id}", $recusa([$desfeito->id], '2020-01-01'), 'o desfeito é recusado em qualquer dia');

        // controles negativos: o dia da entrada, o dia da saída, o animal sem entrada e o ativo sem saída passam
        PresencaNoRebanho::conferir($travados([$novilha->id, $vaca->id, $antigo->id]), '2026-12-03');
        PresencaNoRebanho::conferir($travados([$vaca->id]), '2026-12-05');
        PresencaNoRebanho::conferir($travados([$antigo->id, $novilha->id]), '2030-01-01');
        $this->addToAssertionCount(1);
    }

    // ---- FatoQueSegura ---------------------------------------------------------------------------------

    public function test_o_fato_que_segura_acha_o_primeiro_pela_data_depois_pela_ordem_dos_tipos_depois_pelo_id(): void
    {
        $a = $this->animal('ativo', ['sexo' => 'macho']);
        $b = $this->animal('ativo', ['sexo' => 'macho']);
        $fora = $this->animal('ativo', ['sexo' => 'macho']);
        $agora = now();
        $pesagem = fn (int $animal, string $hora, string $chave) => DB::table('pesagens')->insertGetId(['fazenda_id' => $this->fazenda, 'animal_id' => $animal, 'peso' => 400 + $animal, 'data_pesagem' => $hora, 'chave_idempotencia' => $chave, 'created_at' => $agora, 'updated_at' => $agora]);
        $insumo = $this->comprarVacina();
        $saude = fn (array $animais, string $dia, string $chave) => DB::table('eventos_saude')->insertGetId(['consumo_insumo_id' => DB::table('consumos_insumo')->insertGetId(['fazenda_id' => $this->fazenda, 'insumo_id' => $insumo, 'quantidade' => 1, 'data_consumo' => "{$dia} 10:00:00", 'chave_idempotencia' => "c-{$chave}", 'created_at' => $agora, 'updated_at' => $agora]), 'fazenda_id' => $this->fazenda, 'animal_ids' => json_encode($animais), 'descricao' => 'Vacina', 'data_aplicacao' => "{$dia} 10:00:00", 'chave_idempotencia' => $chave, 'created_at' => $agora, 'updated_at' => $agora]);

        $this->assertNull(FatoQueSegura::primeiro([$a->id, $b->id], '2026-12-03'), 'sem fato nenhum');
        $pesagem($fora->id, '2026-12-04 09:00:00', 'p-fora');
        $this->assertNull(FatoQueSegura::primeiro([$a->id, $b->id], '2026-12-03'), 'o fato de outro animal não segura');

        $pesagem($a->id, '2026-12-02 09:00:00', 'p-antes');
        $this->assertNull(FatoQueSegura::primeiro([$a->id], '2026-12-03'), 'o fato de antes do dia não segura');

        $mesmoDia = $pesagem($a->id, '2026-12-03 09:00:00', 'p-mesmo-dia');
        $this->assertSame(['tipo' => 'pesagem', 'id' => $mesmoDia, 'animal_id' => $a->id, 'data' => '2026-12-03'], FatoQueSegura::primeiro([$a->id], '2026-12-03'), 'o mesmo dia segura (>=)');

        // empate de data: o tipo da frente na ordem fixa (saúde antes de pesagem), citando o menor animal do evento
        $vacina = $saude([$b->id, $a->id], '2026-12-03', 's-1');
        $this->assertSame(['tipo' => 'evento_saude', 'id' => $vacina, 'animal_id' => $a->id, 'data' => '2026-12-03'], FatoQueSegura::primeiro([$a->id, $b->id], '2026-12-03'));

        // a data menor vence a ordem dos tipos: a vacina do b é do dia 9 e a pesagem do b é do dia 5
        $pesagemDoB = $pesagem($b->id, '2026-12-05 07:00:00', 'p-b');
        $saude([$b->id], '2026-12-09', 's-tardia');
        $primeiroDoB = FatoQueSegura::primeiro([$b->id], '2026-12-04');
        $this->assertSame(['pesagem', $pesagemDoB], [$primeiroDoB['tipo'], $primeiroDoB['id']]);

        // a vacina desfeita (DE12) deixa de segurar; o fato do chamador disputa o primeiro
        Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'evento_saude', 'registro_id' => $vacina, 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'des-1']);
        $this->assertSame('pesagem', FatoQueSegura::primeiro([$a->id], '2026-12-03')['tipo']);
        $parcela = ['tipo' => 'forma_pagamento', 'id' => 5, 'animal_id' => null, 'data' => '2026-12-01'];
        $this->assertSame($parcela, FatoQueSegura::primeiro([$a->id], '2026-12-03', [$parcela]), 'o fato do chamador, de data menor, vem primeiro');
    }

    public function test_o_fato_que_segura_le_a_venda_atual_a_morte_a_transferencia_no_dia_da_fazenda_e_a_parcela(): void
    {
        $c = $this->comprarGarrotes();
        [$vendido, $morto, $transferido] = [$c['animais'][0], $c['animais'][1], $c['animais'][2]];

        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$vendido], 3510.75, '2026-12-06', 'venda-1')['venda'];
        $this->assertSame(['tipo' => 'venda', 'id' => $venda->id, 'animal_id' => $vendido, 'data' => '2026-12-06'], FatoQueSegura::primeiro([$vendido], '2026-12-03'));
        // a venda corrigida: só a versão atual segura
        $nova = app(VendaService::class)->corrigir($this->usuarioId, $venda->id, [$vendido], 3600.25, 'correcao-1')['venda'];
        $this->assertSame($nova->id, FatoQueSegura::primeiro([$vendido], '2026-12-03')['id']);
        // desfeita a venda atual (pagamento com animal, DF3), ela solta
        Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'venda', 'registro_id' => $nova->id, 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'des-venda']);
        $this->assertNull(FatoQueSegura::primeiro([$vendido], '2026-12-03'));

        $morte = app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$morto], 'raio', '2026-12-06', 'morte-1')['morte'];
        $this->assertSame(['tipo' => 'morte', 'id' => $morte->id, 'animal_id' => $morto, 'data' => '2026-12-06'], FatoQueSegura::primeiro([$morto], '2026-12-03'));

        // 07/12 01:30 UTC é 06/12 21:30 em Brasília: o dia da fazenda de origem é 06/12 (DAr12)
        Carbon::setTestNow('2026-12-07 01:30:00');
        $transferencia = app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $this->outraFazendaDoTitular(), [$transferido], 'transferencia-1')['transferencia'];
        $this->assertSame(['tipo' => 'transferencia', 'id' => $transferencia->id, 'animal_id' => $transferido, 'data' => '2026-12-06'], FatoQueSegura::primeiro([$transferido], '2026-12-03'));
        $this->assertNull(FatoQueSegura::primeiro([$transferido], '2026-12-07'), 'o dia 06 (da fazenda) é antes do 07');
    }

    public function test_a_parcela_paga_fora_do_dia_da_compra_ou_com_animal_segura_e_a_paga_no_dia_em_dinheiro_nao(): void
    {
        Carbon::setTestNow('2026-12-06 15:00:00');
        $p = $this->comprarGarrotesParcelados('2026-12-06', 'compra-parcelada-2');
        $obrigacao = (int) DB::table('formas_pagamento')->where('id', $p['parcelas'][0])->value('obrigacao_financeira_id');
        $parcelas = fn () => DB::table('formas_pagamento')->where('obrigacao_financeira_id', $obrigacao)->orderBy('id')->get();

        $this->assertNull(FatoQueSegura::parcelaQueSegura($parcelas(), '2026-12-06'), 'a entrada foi paga em dinheiro na data da compra');
        $fato = FatoQueSegura::parcelaQueSegura($parcelas(), '2026-12-03');
        $this->assertSame(['tipo' => 'forma_pagamento', 'id' => $p['parcelas'][0], 'animal_id' => null, 'data' => '2026-12-06'], $fato);
        $this->assertNull(FatoQueSegura::parcelaQueSegura([], '2026-12-03'));

        // a mesma entrada, paga com animal na data da compra, segura: o animal entregue só volta pelo desfazer do
        // pagamento. Escrita direto na tabela (sem a guarda do modelo), só para mudar o meio.
        DB::table('formas_pagamento')->where('id', $p['parcelas'][0])->update(['meio_liquidacao' => 'especie']);
        $this->assertSame(['tipo' => 'forma_pagamento', 'id' => $p['parcelas'][0], 'animal_id' => null, 'data' => '2026-12-06'],
            FatoQueSegura::parcelaQueSegura($parcelas(), '2026-12-06'));
    }

    // ---- SaidaDoRebanho ----------------------------------------------------------------------------------

    /** @return array{int, int, int, int} o protocolo e as etapas implante (feita), prostaglandina e retirada (abertas) */
    private function protocolo(array $animais, string $inicio = '2026-12-01'): array
    {
        $agora = now();
        $protocolo = DB::table('protocolos_reprodutivos')->insertGetId(['fazenda_id' => $this->fazenda, 'animal_ids' => json_encode($animais), 'data_inicio' => "{$inicio} 08:00:00", 'status' => 'em_andamento', 'chave_idempotencia' => 'prot-'.uniqid(), 'created_at' => $agora, 'updated_at' => $agora]);
        $etapa = fn (string $tipo, ?string $feita) => DB::table('etapas_protocolo')->insertGetId(['fazenda_id' => $this->fazenda, 'protocolo_reprodutivo_id' => $protocolo, 'tipo' => $tipo, 'data_prevista' => "{$inicio} 00:00:00", 'data_realizada' => $feita, 'created_at' => $agora, 'updated_at' => $agora]);

        return [$protocolo, $etapa('implante', "{$inicio} 08:00:00"), $etapa('prostaglandina', null), $etapa('retirada_ia', null)];
    }

    public function test_a_saida_fecha_as_etapas_abertas_e_reabrir_so_as_que_ela_fechou(): void
    {
        $mimosa = $this->animal();
        $estrela = $this->animal();
        [$daMimosa, $implante, $prosta, $retirada] = $this->protocolo([$mimosa->id]);
        [$daEstrela, , $prostaEstrela] = $this->protocolo([$estrela->id], '2026-12-02');

        SaidaDoRebanho::fecharProtocolos([$mimosa->id], '2026-12-05', 'venda', 31);

        $etapas = DB::table('etapas_protocolo')->whereIn('id', [$implante, $prosta, $retirada, $prostaEstrela])->get()->keyBy('id');
        $this->assertNull($etapas[$implante]->nao_feita_em, 'a etapa já feita não muda');
        $this->assertNotNull($etapas[$implante]->data_realizada);
        foreach ([$prosta, $retirada] as $id) {
            $this->assertSame(['2026-12-05', 'venda', 31], [substr((string) $etapas[$id]->nao_feita_em, 0, 10), $etapas[$id]->saida_tipo, (int) $etapas[$id]->saida_id]);
        }
        $this->assertNull($etapas[$prostaEstrela]->nao_feita_em, 'o protocolo de outro animal fica aberto');
        $this->assertSame('2026-12-05', substr((string) DB::table('protocolos_reprodutivos')->where('id', $daMimosa)->value('interrompido_em'), 0, 10));
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $daEstrela)->value('interrompido_em'));

        // a Estrela sai por outra saída; reabrir a da Mimosa não toca nela
        SaidaDoRebanho::fecharProtocolos([$estrela->id], '2026-12-06', 'morte', 9);
        SaidaDoRebanho::reabrirProtocolos('venda', 31);
        $this->assertNull(DB::table('etapas_protocolo')->where('id', $prosta)->value('nao_feita_em'));
        $this->assertNull(DB::table('etapas_protocolo')->where('id', $prosta)->value('saida_tipo'));
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $daMimosa)->value('interrompido_em'));
        $this->assertSame('morte', DB::table('etapas_protocolo')->where('id', $prostaEstrela)->value('saida_tipo'));
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $daEstrela)->value('interrompido_em'));
    }

    public function test_o_protocolo_de_varios_animais_so_fecha_quando_nenhum_fica_no_rebanho_lc27(): void
    {
        $a = $this->animal();
        $b = $this->animal();
        [$protocolo, , $prosta] = $this->protocolo([$a->id, $b->id]);

        SaidaDoRebanho::fecharProtocolos([$a->id], '2026-12-04', 'venda', 11);
        $this->assertNull(DB::table('etapas_protocolo')->where('id', $prosta)->value('nao_feita_em'), 'o b continua no rebanho');
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));

        $a->update(['status' => 'vendido', 'data_saida' => '2026-12-04']);
        $b->update(['status' => 'morto', 'data_saida' => '2026-12-06']);
        SaidaDoRebanho::fecharProtocolos([$b->id], '2026-12-06', 'morte', 12);
        $this->assertSame(['morte', 12], [DB::table('etapas_protocolo')->where('id', $prosta)->value('saida_tipo'), (int) DB::table('etapas_protocolo')->where('id', $prosta)->value('saida_id')], 'a que tira o último fica gravada');

        // a reabertura limitada aos animais: o filtro de um animal que não está no protocolo não reabre nada
        SaidaDoRebanho::reabrirProtocolos('morte', 12, [$b->id + 1000]);
        $this->assertSame('morte', DB::table('etapas_protocolo')->where('id', $prosta)->value('saida_tipo'));
        SaidaDoRebanho::reabrirProtocolos('morte', 12, [$b->id]);
        $this->assertNull(DB::table('etapas_protocolo')->where('id', $prosta)->value('saida_tipo'));
    }

    public function test_o_protocolo_concluido_nao_e_interrompido(): void
    {
        $mimosa = $this->animal();
        [$protocolo, , $prosta] = $this->protocolo([$mimosa->id]);
        DB::table('etapas_protocolo')->where('id', $prosta)->update(['data_realizada' => '2026-12-03 00:00:00']);
        DB::table('protocolos_reprodutivos')->where('id', $protocolo)->update(['status' => 'concluido']);

        SaidaDoRebanho::fecharProtocolos([$mimosa->id], '2026-12-05', 'venda', 40);

        $this->assertSame(0, DB::table('etapas_protocolo')->whereNotNull('nao_feita_em')->count());
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
    }
}
