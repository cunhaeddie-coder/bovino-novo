<?php

namespace Tests\Feature\VerticalTransferenciaFazenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\LoteService;
use App\Services\NascimentoService;
use App\Services\PesagemService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\VerticalTransferenciaFazenda\Concerns\PreparaTransferencia;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB5, DE5, DE7, DE13, desenho 8, INV-052 nova): desfazer a transferência inteira
 * (`POST /api/transferencias/{id}/desfazer`). Os animais da origem reabrem, UMA vez, e voltam como estavam,
 * inclusive ao lote; os do destino ficam `desfeito`; a transferência continua gravada, com a linha em
 * `desfazeres`. Recusa, sem efeito, quando um animal dela teve fato no destino depois da chegada, com a frase
 * do desenho 8. Nenhum outro caminho reabre um animal transferido. Escritos antes do código (E4-A2.03): hoje
 * falham porque a rota não existe e a guarda do `Animal` não aceita `transferido` -> `ativo` por caminho nenhum.
 * Valores diferentes em tudo (R3); os dias saem de `HojeDaFazenda`.
 */
class DesfazerTransferenciaTest extends TestCase
{
    use PreparaTransferencia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAsDuasFazendas();
    }

    /**
     * As três novilhas no lote Novilhas de reposição e no piquete Açude, transferidas há 3 dias.
     *
     * @return array{compra: int, animais: list<int>, lote: int, piquete: int, transferencia: int, dia: string}
     */
    private function transferirAsTres(string $chave = 'transferencia-1'): array
    {
        $c = $this->comprarNovilhas();
        $lugar = $this->porNoLoteENoPiquete($c['animais'], 'Novilhas de reposição', 'Açude');
        $dia = $this->dia(3);
        $this->transferir($c['animais'], null, $dia, $chave)->assertStatus(201);

        return $c + $lugar + ['transferencia' => (int) DB::table('transferencias_fazenda')->where('chave_idempotencia', $chave)->value('id'), 'dia' => $dia];
    }

    // ---- os efeitos ---------------------------------------------------------------------------

    public function test_efeitos_exatos_de_desfazer_a_transferencia(): void
    {
        $t = $this->transferirAsTres();
        $linhaDaTransferencia = (array) DB::table('transferencias_fazenda')->where('id', $t['transferencia'])->first();
        $destinos = array_map(fn (int $id) => $this->noDestino($id), $t['animais']);
        $custosDoDestino = DB::table('animais')->whereIn('id', $destinos)->orderBy('id')->pluck('custo_aquisicao')->all();
        $antes = $this->retrato();
        $contas = $this->contas();
        $eventosOrigem = DB::table('eventos_dominio')->where('fazenda_id', $this->fazenda)->count();
        $eventosDestino = DB::table('eventos_dominio')->where('fazenda_id', $this->destino)->count();

        $resposta = $this->desfazerTransferencia($t['transferencia'], 'desfaz-1');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);

        // os da origem reabrem, como estavam: ativos, sem saída, com o custo, o lote e o piquete de antes
        $origem = DB::table('animais')->whereIn('id', $t['animais'])->orderBy('id')->get();
        $this->assertSame(['1810.40', '2275.15', '2490.90'], $origem->pluck('custo_aquisicao')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());
        foreach ($origem as $animal) {
            $this->assertSame('ativo', $animal->status);
            $this->assertNull($animal->data_saida);
            $this->assertSame($t['lote'], (int) $animal->lote_id, 'a volta ao lote');
            $this->assertSame($t['piquete'], (int) $animal->piquete_id);
        }
        $this->assertSame(3, DB::table('animais')->where('lote_id', $t['lote'])->where('status', 'ativo')->count());

        // os do destino ficam desfeitos, no dia do desfazer, e não contam
        $nosDestino = DB::table('animais')->whereIn('id', $destinos)->orderBy('id')->get();
        foreach ($nosDestino as $animal) {
            $this->assertSame('desfeito', $animal->status);
            $this->assertSame($this->dia(0), substr((string) $animal->data_saida, 0, 10));
        }
        $this->assertSame($custosDoDestino, $nosDestino->pluck('custo_aquisicao')->all(), 'o custo não muda');
        $this->assertSame(0, Animal::where('fazenda_id', $this->destino)->where('status', 'ativo')->count());

        // a transferência não muda (INV-026): o desfazer é um fato novo
        $this->assertSame($linhaDaTransferencia, (array) DB::table('transferencias_fazenda')->where('id', $t['transferencia'])->first());
        $desfazer = DB::table('desfazeres')->sole();
        $this->assertSame('transferencia', $desfazer->tipo);
        $this->assertSame($t['transferencia'], (int) $desfazer->registro_id);
        $this->assertSame($this->usuarioId, (int) $desfazer->usuario_id);
        $this->assertContains((int) $desfazer->fazenda_id, [$this->fazenda, $this->destino]);

        // o evento nas duas fazendas (`transferencia_desfeita`, LC2.2) e nada nas contas
        $this->assertGreaterThan($eventosOrigem, DB::table('eventos_dominio')->where('fazenda_id', $this->fazenda)->count());
        $this->assertGreaterThan($eventosDestino, DB::table('eventos_dominio')->where('fazenda_id', $this->destino)->count());
        $this->assertSame($contas, $this->contas(), 'sem dinheiro, as contas não mudam');
        $depois = $this->retrato();
        $this->assertSame($antes['animais'], $depois['animais'], 'nenhum animal nasce nem some');
        $this->assertSame($antes['desfazeres'] + 1, $depois['desfazeres']);
        $this->assertSame($antes['transferencias_fazenda'], $depois['transferencias_fazenda']);

        // o destino mostra o animal desfeito na ficha; a origem, ativo e sem "Veio da…"
        $this->auth()->getJson("/api/animais/{$destinos[0]}?fazenda_id={$this->destino}")->assertOk()->assertJsonPath('animal.status', 'desfeito');
        $this->auth()->getJson("/api/animais/{$t['animais'][0]}?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('animal.status', 'ativo');
    }

    public function test_o_lote_ganha_o_registro_da_volta(): void
    {
        $t = $this->transferirAsTres();
        $this->desfazerTransferencia($t['transferencia'])->assertStatus(201);

        // LC2.2: o último registro do lote é `voltaram`, com os animais e quem
        $lote = $this->auth()->getJson("/api/lotes/{$t['lote']}?fazenda_id={$this->fazenda}")->assertOk();
        $registro = $lote->json('lote.historico.0') ?? $lote->json('historico.0');
        $this->assertEqualsCanonicalizing($t['animais'], $registro['animal_ids']);
        $this->assertSame('Bruno Costa', $registro['usuario']);
        $this->assertSame(3, count($lote->json('lote.animais') ?? $lote->json('animais')));
    }

    public function test_a_volta_ao_lote_vem_do_lote_guardado_e_o_lote_desfeito_volta_sem_lote(): void
    {
        // LC2.23: a linha da transferência guarda o lote de antes; o desfazer devolve o animal a ele, e só a ele.
        $t = $this->transferirAsTres('transferencia-lote-vivo');
        $outroLote = (int) DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Outro lote', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([$t['lote'], $t['lote'], $t['lote']], DB::table('transferencia_animal')->where('transferencia_id', $t['transferencia'])->orderBy('animal_origem_id')->pluck('lote_id')->map(fn ($id) => (int) $id)->all());

        $this->desfazerTransferencia($t['transferencia'], 'desfaz-lote-vivo')->assertStatus(201);

        $this->assertSame(3, DB::table('animais')->whereIn('id', $t['animais'])->where('lote_id', $t['lote'])->count(), 'voltam ao lote guardado');
        $this->assertSame(0, DB::table('animais')->where('lote_id', $outroLote)->count(), 'a nenhum outro');
        $this->assertSame(1, DB::table('lote_historico')->where('lote_id', $t['lote'])->where('tipo', 'voltaram')->count());

        // o controle: com o lote desfeito antes do desfazer, o animal volta sem lote e sem linha de `voltaram`
        $lote = (int) DB::table('lotes')->insertGetId(['fazenda_id' => $this->fazenda, 'nome' => 'Lote que vai ser desfeito', 'created_at' => now(), 'updated_at' => now()]);
        $a = $this->animalNaOrigem(['lote_id' => $lote]);
        $b = $this->animalNaOrigem(['lote_id' => $lote]);
        $this->transferir([$a->id, $b->id], null, $this->dia(2), 'transferencia-lote-desfeito')->assertStatus(201);
        $segunda = (int) DB::table('transferencias_fazenda')->where('chave_idempotencia', 'transferencia-lote-desfeito')->value('id');
        app(LoteService::class)->desfazer($this->usuarioId, $this->fazenda, $lote, 'lote-desfeito-antes');

        $this->desfazerTransferencia($segunda, 'desfaz-lote-desfeito')->assertStatus(201);

        foreach ([$a->id, $b->id] as $id) {
            $this->assertSame('ativo', DB::table('animais')->where('id', $id)->value('status'));
            $this->assertNull(DB::table('animais')->where('id', $id)->value('lote_id'), 'nenhum animal aponta para lote desfeito');
        }
        $this->assertSame(0, DB::table('lote_historico')->where('lote_id', $lote)->where('tipo', 'voltaram')->count());
        $this->assertSame(1, DB::table('lote_historico')->where('lote_id', $lote)->where('tipo', 'transferidos')->count());
    }

    public function test_as_etapas_do_protocolo_fechadas_pela_transferencia_reabrem(): void
    {
        $vaca = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto']);
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], $this->dia(8).' 08:00:00', 'protocolo-1')['protocolo']->id;
        $implante = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->where('tipo', 'implante')->first();
        $this->transferir([$vaca->id, $outra->id], null, $this->dia(3), 'transf-protocolo')->assertStatus(201);
        $transferencia = (int) DB::table('transferencias_fazenda')->value('id');

        $fechadas = DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->get();
        $this->assertCount(2, $fechadas, 'a transferência fechou as etapas que faltavam');
        $this->assertSame(['transferencia'], $fechadas->pluck('saida_tipo')->unique()->all());
        $this->assertSame([$transferencia], $fechadas->pluck('saida_id')->map(fn ($id) => (int) $id)->unique()->all());
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));

        $this->desfazerTransferencia($transferencia)->assertStatus(201);

        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('nao_feita_em')->count(), 'as etapas reabrem (INV-012)');
        $this->assertSame(0, DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->whereNotNull('saida_tipo')->count());
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
        $this->assertEquals($implante->data_realizada, DB::table('etapas_protocolo')->where('id', $implante->id)->value('data_realizada'), 'a etapa que já tinha sido feita não muda');
    }

    // ---- o que segura o desfazer -----------------------------------------------------------------

    public function test_a_pesagem_no_destino_segura_com_a_frase_do_desenho_8_e_nada_muda(): void
    {
        $t = $this->transferirAsTres();
        $destinoId = $this->noDestino($t['animais'][1]);
        $pesagem = app(PesagemService::class)->registrar($this->usuarioId, $this->destino, $destinoId, 301.7, $this->dia(2), 'pesagem-destino')['pesagem'];
        $antes = $this->retrato();

        $resposta = $this->desfazerTransferencia($t['transferencia'], 'desfaz-recusado');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a novilha nº {$destinoId} foi pesada na Fazenda Santa Luzia em {$this->br($this->dia(2))}.");
        $resposta->assertJsonPath('fato.tipo', 'pesagem');
        $resposta->assertJsonPath('fato.id', $pesagem->id);
        $resposta->assertJsonPath('fato.animal_id', $destinoId);
        $resposta->assertJsonPath('fato.data', $this->dia(2));
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame('transferido', DB::table('animais')->where('id', $t['animais'][1])->value('status'));
    }

    public function test_o_fato_no_proprio_dia_da_chegada_tambem_segura(): void
    {
        // LC2.25: "depois da chegada" (RB5) vale com o dia da chegada, a leitura da LC4 (`>=`),
        // a mesma de todo desfazer da etapa 4: o fato lançado de propósito no animal segura.
        $t = $this->transferirAsTres();
        $destinoId = $this->noDestino($t['animais'][0]);
        app(PesagemService::class)->registrar($this->usuarioId, $this->destino, $destinoId, 288.4, $t['dia'], 'pesagem-no-dia');

        $this->desfazerTransferencia($t['transferencia'])->assertStatus(422)->assertJsonPath('fato.data', $t['dia']);
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_a_venda_no_destino_segura(): void
    {
        $t = $this->transferirAsTres();
        $destinoId = $this->noDestino($t['animais'][2]);
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->destino, [$destinoId], 2980.0, $this->dia(1).' 10:00:00', 'venda-destino')['venda'];
        $antes = $this->retrato();

        $resposta = $this->desfazerTransferencia($t['transferencia']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('fato.tipo', 'venda');
        $resposta->assertJsonPath('fato.id', $venda->id);
        $resposta->assertJsonPath('fato.animal_id', $destinoId);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_controle_o_fato_de_outro_animal_do_destino_nao_segura(): void
    {
        $t = $this->transferirAsTres();
        $deFora = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'jovem'], $this->destino);
        $deFora->update(['data_entrada' => $this->dia(10)]);
        app(PesagemService::class)->registrar($this->usuarioId, $this->destino, $deFora->id, 266.3, $this->dia(2), 'pesagem-de-fora');

        $this->desfazerTransferencia($t['transferencia'])->assertStatus(201);

        $this->assertSame('ativo', DB::table('animais')->where('id', $deFora->id)->value('status'), 'o animal do destino que não veio dela não muda');
        $this->assertSame(3, DB::table('animais')->whereIn('id', $t['animais'])->where('status', 'ativo')->count());
    }

    // ---- a segunda vez, o reenvio e o caminho único --------------------------------------------------

    public function test_a_segunda_vez_e_recusada_e_o_reenvio_devolve_o_mesmo(): void
    {
        $t = $this->transferirAsTres();
        $this->desfazerTransferencia($t['transferencia'], 'desfaz-primeira')->assertStatus(201);
        $antes = $this->retrato();

        $reenvio = $this->desfazerTransferencia($t['transferencia'], 'desfaz-primeira');
        $outra = $this->desfazerTransferencia($t['transferencia'], 'desfaz-segunda');

        $reenvio->assertSuccessful();
        $reenvio->assertJsonPath('reenvio_detectado', true);
        $outra->assertStatus(422);
        $outra->assertJsonPath('mensagem', "Esta transferência já foi desfeita em {$this->br($this->dia(0))}.");
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    public function test_nenhum_outro_caminho_reabre_o_animal_transferido(): void
    {
        $t = $this->transferirAsTres();
        $origem = Animal::findOrFail($t['animais'][0]);

        try {
            $origem->update(['status' => 'ativo', 'data_saida' => null]);
            $this->fail('o animal transferido não reabre por um update');
        } catch (LogicException) {
            $this->assertSame('transferido', DB::table('animais')->where('id', $origem->id)->value('status'));
        }

        // depois do desfazer, a guarda libera o da origem uma vez; o do destino fica fechado de vez
        $this->desfazerTransferencia($t['transferencia'])->assertStatus(201);
        $this->assertSame('ativo', DB::table('animais')->where('id', $origem->id)->value('status'));
        $this->expectException(LogicException::class);
        Animal::findOrFail($this->noDestino($origem->id))->update(['status' => 'ativo', 'data_saida' => null]);
    }

    public function test_o_desfazer_vale_para_a_ultima_transferencia_do_animal_e_uma_vez_so(): void
    {
        $t = $this->transferirAsTres();
        $this->desfazerTransferencia($t['transferencia'], 'desfaz-t1')->assertStatus(201);
        $this->transferir($t['animais'], null, $this->dia(1), 'transferencia-2')->assertStatus(201);
        $segunda = (int) DB::table('transferencias_fazenda')->where('chave_idempotencia', 'transferencia-2')->value('id');
        $this->assertNotSame($t['transferencia'], $segunda);

        // a segunda transferência fechou os animais de novo, e o desfazer da primeira não os reabre
        $this->desfazerTransferencia($t['transferencia'], 'desfaz-t1-de-novo')->assertStatus(422);
        try {
            Animal::findOrFail($t['animais'][0])->update(['status' => 'ativo', 'data_saida' => null]);
            $this->fail('a segunda transferência não tem desfazer: a linha não reabre');
        } catch (LogicException) {
            $this->assertSame('transferido', DB::table('animais')->where('id', $t['animais'][0])->value('status'));
        }

        $this->desfazerTransferencia($segunda, 'desfaz-t2')->assertStatus(201);
        $this->assertSame(3, DB::table('animais')->whereIn('id', $t['animais'])->where('status', 'ativo')->count());
        $this->assertSame(2, DB::table('desfazeres')->count());
    }

    public function test_desfeita_a_transferencia_o_animal_volta_a_vender_e_a_compra_dele_volta_a_se_desfazer(): void
    {
        $t = $this->transferirAsTres();

        // enquanto a transferência vale, ela segura o desfazer da compra (DE5)
        $this->desfazerCompra($t['compra'], 'compra-segura')->assertStatus(422)->assertJsonPath('fato.tipo', 'transferencia');

        $this->desfazerTransferencia($t['transferencia'])->assertStatus(201);

        // desfeita, ela não segura mais, e o animal reaberto vende como qualquer outro
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$t['animais'][0]], 2900.0, $this->dia(0).' 09:00:00', 'venda-depois')['venda'];
        $this->assertSame('vendido', DB::table('animais')->where('id', $t['animais'][0])->value('status'));
        $this->assertNotNull($venda->id);
        $this->desfazerCompra($t['compra'], 'compra-solta')->assertStatus(422)->assertJsonPath('fato.tipo', 'venda'); // agora quem segura é a venda
        $this->assertSame(2, DB::table('animais')->whereIn('id', [$t['animais'][1], $t['animais'][2]])->where('status', 'ativo')->count());
    }

    // ---- o acesso (DE13): as duas fazendas ------------------------------------------------------------

    public function test_so_quem_opera_as_duas_fazendas_desfaz(): void
    {
        $t = $this->transferirAsTres();
        $soOrigem = $this->umaSegundaPessoa('carla@origem.com', [$this->fazenda => 'gerente']);
        $soDestino = $this->umaSegundaPessoa('diego@destino.com', [$this->destino => 'gerente']);
        $estranha = $this->umaSegundaPessoa('elisa@fora.com', []);
        $antes = $this->retrato();
        $inexistente = $this->desfazerTransferencia(987654, 'desfaz-inexistente');

        foreach ([[$soOrigem, $this->fazenda], [$soDestino, $this->destino], [$estranha, $this->fazenda]] as $i => [$pessoa, $fazenda]) {
            $recusa = $this->comoPessoa($pessoa)->postJson("/api/transferencias/{$t['transferencia']}/desfazer", [
                'fazenda_id' => $fazenda, 'chave_idempotencia' => "desfaz-sem-acesso-{$i}",
            ]);
            $recusa->assertStatus(422);
            $this->assertSame($inexistente->json('mensagem'), $recusa->json('mensagem'), 'a mesma resposta para quem não opera e para o que não existe');
        }
        $this->assertSame($antes, $this->retrato());

        // o controle: a dona das duas pode, pela fazenda de origem ou pela de destino
        $this->desfazerTransferencia($t['transferencia'], 'desfaz-pelo-destino', [], $this->destino)->assertStatus(201);
    }

    public function test_a_transferencia_de_outro_titular_e_a_que_nao_existe_dao_a_mesma_recusa(): void
    {
        $t = $this->transferirAsTres();
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $dono = $this->umaSegundaPessoa('felipe@vizinha.com', [$vizinha => 'dono']);
        $antes = $this->retrato();

        $dela = $this->comoPessoa($dono)->postJson("/api/transferencias/{$t['transferencia']}/desfazer", ['fazenda_id' => $vizinha, 'chave_idempotencia' => 'desfaz-vizinha']);
        $inexistente = $this->comoPessoa($dono)->postJson('/api/transferencias/987654/desfazer', ['fazenda_id' => $vizinha, 'chave_idempotencia' => 'desfaz-inexistente']);

        $dela->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $dela->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
    }

    // ---- apoio ---------------------------------------------------------------------------------------

    /** @return array<string, int> */
    private function contas(): array
    {
        $contas = [];
        foreach (['compras', 'vendas', 'obrigacoes_financeiras', 'formas_pagamento', 'lancamentos', 'lancamentos_fiscais'] as $tabela) {
            $contas[$tabela] = DB::table($tabela)->count();
        }

        return $contas;
    }

    public function test_o_parto_da_vaca_no_destino_segura_com_a_frase_do_desenho_8_e_o_nascimento_desfeito_solta(): void
    {
        $t = $this->transferirAsTres();
        $vaca = $this->noDestino($t['animais'][2]);
        DB::table('animais')->where('id', $vaca)->update(['categoria' => 'adulto']);
        $nascimento = app(NascimentoService::class)->registrar($this->usuarioId, $this->destino, [['sexo' => 'macho', 'mae_id' => $vaca]], $this->dia(1), 'parto-destino')['nascimento'];
        $bezerro = (int) $nascimento->animal_ids[0];
        $antes = $this->retrato();

        $resposta = $this->desfazerTransferencia($t['transferencia'], 'desfaz-recusado');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "Não dá para desfazer: a vaca nº {$vaca} teve um parto na Fazenda Santa Luzia em {$this->br($this->dia(1))}.");
        $resposta->assertJsonPath('fato.tipo', 'nascimento');
        $resposta->assertJsonPath('fato.id', $bezerro);
        $resposta->assertJsonPath('fato.animal_id', $vaca);
        $resposta->assertJsonPath('fato.data', $this->dia(1));
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('desfazeres')->count());
        $this->assertSame('transferido', DB::table('animais')->where('id', $t['animais'][2])->value('status'));

        // controle: com o nascimento desfeito, a transferência se desfaz
        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->destino, $nascimento->id, 'desfaz-parto-destino');
        $this->desfazerTransferencia($t['transferencia'], 'desfaz-depois-do-parto')->assertStatus(201);
        $this->assertSame('ativo', DB::table('animais')->where('id', $t['animais'][2])->value('status'));
    }
}
