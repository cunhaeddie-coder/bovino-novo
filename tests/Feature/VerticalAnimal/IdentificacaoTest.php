<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Services\MorteService;
use App\Services\VendaService;
use App\Services\VoltaAoRebanhoService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB6, desenho 9, DE14): a identificação do animal (brinco, tatuagem ou chip), um campo de texto
 * opcional que não se repete entre os animais ativos da fazenda. Aparece junto do número ("Novilha nº 38 · brinco
 * 2041"), entra na busca da lista e nas telas de escolher animais, e o animal que saiu do rebanho libera a dela
 * (o `UNIQUE(fazenda_id, identificacao_ativa)` da coluna gerada). A frase da recusa sai do UNIQUE, nunca um erro 500.
 * Escritos antes do código (E4-A2.04): hoje falham porque falta a coluna, a rota e a frase.
 * Valores diferentes em tudo (R3).
 *
 * O parâmetro `busca` da lista e a chave `identificacao` na ficha e na lista estão fixados na LC2.1 e na LC2.30.
 * O brinco tomado enquanto o animal estava fora do rebanho recusa a volta dele (LC2.6).
 */
class IdentificacaoTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    // ---- mostrada e buscável -----------------------------------------------------------------------

    public function test_da_a_identificacao_e_ela_aparece_na_ficha_na_lista_e_na_busca(): void
    {
        $novilha = $this->animal(['raca' => 'Girolando']);
        $outra = $this->animal(['identificacao' => '3077']);
        $semBrinco = $this->animal();

        $this->corrigir($novilha->id, ['identificacao' => '2041'], 'brinco-1')->assertSuccessful();

        $this->assertSame('2041', DB::table('animais')->where('id', $novilha->id)->value('identificacao'));
        $this->auth()->getJson("/api/animais/{$novilha->id}?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('animal.identificacao', '2041');
        $lista = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();
        $porId = collect($lista->json('animais'))->keyBy('id');
        $this->assertSame('2041', $porId[$novilha->id]['identificacao']);
        $this->assertSame('3077', $porId[$outra->id]['identificacao']);
        $this->assertNull($porId[$semBrinco->id]['identificacao'], 'o animal sem brinco não tem identificação');

        $busca = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2041")->assertOk();
        $this->assertSame([$novilha->id], collect($busca->json('animais'))->pluck('id')->all(), 'a busca acha pelo brinco');
        $nada = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=9999")->assertOk();
        $this->assertSame([], $nada->json('animais'), 'o controle: brinco que ninguém tem não acha ninguém');
    }

    public function test_a_mae_na_ficha_vem_com_a_identificacao_mesmo_depois_de_sair_do_rebanho(): void
    {
        // E5-A1.01: a busca de animal do "Corrigir o cadastro" mostra a mãe gravada, que pode já não estar entre os ativos
        $mae = $this->animal(['identificacao' => '4523', 'nome' => 'Estrela', 'categoria' => 'adulto']);
        $semBrinco = $this->animal(['categoria' => 'adulto']);
        $filho = $this->animal(['mae_id' => $mae->id, 'categoria' => 'bezerro']);
        $outroFilho = $this->animal(['mae_id' => $semBrinco->id, 'categoria' => 'bezerro']);
        $mae->update(['status' => 'vendido', 'data_saida' => $this->dia(2)]);

        $this->auth()->getJson("/api/animais/{$filho->id}?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('animal.mae.id', $mae->id)
            ->assertJsonPath('animal.mae.identificacao', '4523')
            ->assertJsonPath('animal.mae.nome', 'Estrela');

        $resposta = $this->auth()->getJson("/api/animais/{$outroFilho->id}?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame($semBrinco->id, $resposta->json('animal.mae.id'));
        $this->assertArrayHasKey('identificacao', $resposta->json('animal.mae'));
        $this->assertNull($resposta->json('animal.mae.identificacao'), 'a mãe sem brinco volta com o campo nulo');
    }

    public function test_a_identificacao_entra_no_historico_com_o_valor_de_antes(): void
    {
        $animal = $this->animal();

        $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-a')->assertSuccessful();
        $this->corrigir($animal->id, ['identificacao' => '2041-B'], 'brinco-b')->assertSuccessful();

        $itens = array_values(array_filter($this->historicoDe($animal->id), fn ($i) => $i['tipo'] === 'cadastro'));
        $this->assertSame([['identificacao' => '2041'], ['identificacao' => null]], array_column($itens, 'antes'));
        $this->assertSame([['identificacao' => '2041-B'], ['identificacao' => '2041']], array_column($itens, 'depois'));
        $this->assertSame('Bruno Costa', $itens[0]['por']);
    }

    public function test_tirar_a_identificacao_libera_o_numero_para_outro_animal(): void
    {
        $primeiro = $this->animal(['identificacao' => '2041']);
        $segundo = $this->animal();

        $this->corrigir($primeiro->id, ['identificacao' => null], 'brinco-tira')->assertSuccessful();
        $this->corrigir($segundo->id, ['identificacao' => '2041'], 'brinco-reusa')->assertSuccessful();

        $this->assertNull(DB::table('animais')->where('id', $primeiro->id)->value('identificacao'));
        $this->assertSame('2041', DB::table('animais')->where('id', $segundo->id)->value('identificacao'));
        $this->assertSame('2041', $this->correcoesDe($primeiro->id)['antes']['identificacao']);
    }

    // ---- não se repete entre os ativos (a frase do desenho 9) ----------------------------------------

    public function test_a_identificacao_repetida_entre_os_ativos_e_recusada_com_a_frase_do_desenho_9(): void
    {
        $dona = $this->animal(['identificacao' => '2041']);
        $outra = $this->animal();
        $foto = $this->fotografia();

        $resposta = $this->corrigir($outra->id, ['identificacao' => '2041'], 'brinco-repetido');

        $resposta->assertStatus(422); // a recusa de regra, nunca um 500 do UNIQUE
        $resposta->assertJsonPath('mensagem', "O brinco 2041 já é da novilha nº {$dona->id}.");
        $this->assertSame($foto, $this->fotografia(), 'a recusa não grava nada');
        $this->corrigir($outra->id, ['identificacao' => '2042'], 'brinco-novo')->assertSuccessful(); // o controle: outro número passa
    }

    public function test_a_mesma_identificacao_vale_em_outra_fazenda(): void
    {
        $vizinha = $this->outraFazenda();
        $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal();

        $this->corrigir($nossa->id, ['identificacao' => '2041'], 'brinco-igual-na-vizinha')->assertSuccessful();

        $this->assertSame(2, DB::table('animais')->where('identificacao', '2041')->count());
    }

    public function test_o_animal_que_saiu_do_rebanho_libera_a_identificacao_dele(): void
    {
        foreach (['vendido', 'morto', 'desfeito', 'transferido'] as $i => $status) {
            $saiu = $this->animal(['identificacao' => "B-{$status}"]);
            DB::table('animais')->where('id', $saiu->id)->update(['status' => $status, 'data_saida' => $this->dia(3)]);
            $novo = $this->animal();

            $this->corrigir($novo->id, ['identificacao' => "B-{$status}"], "brinco-do-{$status}")->assertSuccessful();

            $this->assertSame("B-{$status}", DB::table('animais')->where('id', $novo->id)->value('identificacao'), "o brinco do animal {$status} fica livre");
            $this->assertSame("B-{$status}", DB::table('animais')->where('id', $saiu->id)->value('identificacao'), 'o animal que saiu guarda o dele, para o histórico');
        }
    }

    public function test_o_unique_gerado_recusa_o_segundo_ativo_e_aceita_o_controle(): void
    {
        $this->animal(['identificacao' => '2041']);
        $this->animal(['identificacao' => '2041'], $this->outraFazenda()); // outra fazenda: passa
        $saido = $this->animal(['identificacao' => '2041', 'status' => 'vendido', 'data_saida' => $this->dia(2)]); // quem saiu: passa
        $this->assertNotNull($saido->id);

        try {
            $this->animal(['identificacao' => '2041']);
            $this->fail('o segundo ativo com o mesmo brinco na mesma fazenda tem de ser recusado pelo banco');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode(), 'violação de unicidade, não coluna que falta');
        }
        $this->assertSame(1, DB::table('animais')->where('fazenda_id', $this->fazenda)->where('status', 'ativo')->where('identificacao', '2041')->count());
    }

    // ---- o brinco tomado enquanto o animal estava fora (LC2.6) ------------------------------------------

    public function test_anular_a_venda_recusa_o_animal_cujo_brinco_ja_e_de_outro_ativo(): void
    {
        $vendido = $this->animal(['identificacao' => '2041']);
        $livre = $this->animal(['identificacao' => '2088']);
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$vendido->id, $livre->id], 5120.0, $this->dia(3), 'venda-brinco')['venda'];
        // o brinco do vendido ficou livre, e outro animal o tomou
        $dono = $this->animal();
        $this->corrigir($dono->id, ['identificacao' => '2041'], 'brinco-tomado')->assertSuccessful();
        $foto = $this->fotografia();
        $contas = $this->contas();

        // a frase está na FR1: só a recusa (422, nunca 500) e a falta de efeito; a venda cai inteira, o `$livre` também não volta
        $this->auth()->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anula-brinco'])->assertStatus(422);

        $this->assertSame($foto, $this->fotografia());
        $this->assertSame($contas, $this->contas());
        $this->assertSame('vendido', DB::table('animais')->where('id', $vendido->id)->value('status'));
        $this->assertSame('2041', DB::table('animais')->where('id', $vendido->id)->value('identificacao'), 'o brinco do vendido não se apaga');

        // controle: o dono do brinco sai do rebanho (tira o brinco) e a anulação volta com os dois
        $this->corrigir($dono->id, ['identificacao' => null], 'brinco-solto')->assertSuccessful();
        $this->auth()->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anula-brinco-ok'])->assertStatus(201);
        $this->assertSame('ativo', DB::table('animais')->where('id', $vendido->id)->value('status'));
        $this->assertSame('2041', DB::table('animais')->where('id', $vendido->id)->value('identificacao'));
        $this->assertSame('ativo', DB::table('animais')->where('id', $livre->id)->value('status'));
    }

    /** E4-A2.10, ponto 2: dois animais que voltam juntos com o mesmo brinco são recusados com a frase (nunca 500), com o controle. */
    public function test_anular_a_venda_recusa_dois_animais_que_voltam_juntos_com_o_mesmo_brinco(): void
    {
        $primeiro = $this->animal(['identificacao' => '2041']);
        $segundo = $this->animal(['identificacao' => '2088']);
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$primeiro->id, $segundo->id], 6240.0, $this->dia(3), 'venda-dois-brincos')['venda'];
        // os dois vendidos, com o mesmo brinco (a coluna gerada só vale para os ativos)
        DB::table('animais')->where('id', $segundo->id)->update(['identificacao' => '2041']);
        $foto = $this->fotografia();
        $contas = $this->contas();

        $resposta = $this->auth()->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anula-dois-brincos']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "A novilha nº {$primeiro->id} volta com o brinco 2041, que também é da novilha nº {$segundo->id}, que volta junto. Corrija o brinco de uma delas antes.");
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame($contas, $this->contas());

        // o controle: com os brincos diferentes a anulação volta os dois
        DB::table('animais')->where('id', $segundo->id)->update(['identificacao' => '2088']);
        $this->auth()->postJson("/api/vendas/{$venda->id}/anular", ['chave_idempotencia' => 'anula-dois-brincos-ok'])->assertStatus(201);
        $this->assertSame(['ativo', 'ativo'], DB::table('animais')->whereIn('id', [$primeiro->id, $segundo->id])->orderBy('id')->pluck('status')->all());
    }

    /** E4-A2.10, ponto 2: o mesmo vale para a correção da venda que devolve animais e para o desfazer da morte de vários. */
    public function test_corrigir_a_venda_e_desfazer_a_morte_recusam_dois_que_voltam_juntos_com_o_mesmo_brinco(): void
    {
        $a = $this->animal(['identificacao' => '3101']);
        $b = $this->animal(['identificacao' => '3102']);
        $c = $this->animal(['identificacao' => '3103']);
        $venda = app(VendaService::class)->registrar($this->usuarioId, $this->fazenda, [$a->id, $b->id, $c->id], 7410.0, $this->dia(4), 'venda-tres-brincos')['venda'];
        DB::table('animais')->where('id', $b->id)->update(['identificacao' => '3101']);
        $foto = $this->fotografia();

        try {
            app(VendaService::class)->corrigir($this->usuarioId, $venda->id, [$c->id], 2580.0, 'corrige-tres-brincos');
            $this->fail('Os dois que voltam juntos com o mesmo brinco devem ser recusados.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('volta com o brinco 3101, que também é d', $e->getMessage());
        }
        $this->assertSame($foto, $this->fotografia());
        // o controle: a correção que devolve só um deles passa
        app(VendaService::class)->corrigir($this->usuarioId, $venda->id, [$b->id, $c->id], 5160.0, 'corrige-tres-brincos-ok');
        $this->assertSame('ativo', DB::table('animais')->where('id', $a->id)->value('status'));

        // a morte de dois com o mesmo brinco (o brinco do segundo é tomado em PHP só enquanto está fora): o desfazer recusa
        $d = $this->animal(['identificacao' => '4101']);
        $e = $this->animal(['identificacao' => '4102']);
        $morte = app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$d->id, $e->id], 'doença', $this->dia(2), 'morte-dois-brincos')['morte'];
        DB::table('animais')->where('id', $e->id)->update(['identificacao' => '4101']);
        $foto = $this->fotografia();
        $resposta = $this->auth()->postJson("/api/mortes/{$morte->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-morte-brincos']);
        $resposta->assertStatus(422);
        $this->assertStringContainsString('volta com o brinco 4101, que também é d', $resposta->json('mensagem'));
        $this->assertSame($foto, $this->fotografia());
        DB::table('animais')->where('id', $e->id)->update(['identificacao' => '4102']);
        $this->auth()->postJson("/api/mortes/{$morte->id}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-morte-brincos-ok'])->assertStatus(201);
    }

    public function test_a_volta_do_sumido_recusa_o_brinco_que_ja_e_de_outro_ativo(): void
    {
        $sumido = $this->animal(['identificacao' => '3355']);
        app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$sumido->id], 'desaparecido', $this->dia(6), 'sumiu-brinco', 'sumico');
        $dono = $this->animal();
        $this->corrigir($dono->id, ['identificacao' => '3355'], 'brinco-do-sumido')->assertSuccessful();
        $foto = $this->fotografia();

        $recusou = false;
        try {
            app(VoltaAoRebanhoService::class)->voltar($this->usuarioId, $this->fazenda, $sumido->id, $this->dia(2), 'volta-brinco');
        } catch (\DomainException) {
            $recusou = true;
        }
        $this->assertTrue($recusou, 'a volta devia ser recusada (e nunca virar QueryException)');
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame('sumido', DB::table('animais')->where('id', $sumido->id)->value('status'));
        $this->assertSame('3355', DB::table('animais')->where('id', $sumido->id)->value('identificacao'));

        // controle: com o brinco solto, o sumido volta com o dele
        $this->corrigir($dono->id, ['identificacao' => null], 'brinco-do-sumido-solto')->assertSuccessful();
        app(VoltaAoRebanhoService::class)->voltar($this->usuarioId, $this->fazenda, $sumido->id, $this->dia(2), 'volta-brinco-ok');
        $this->assertSame('ativo', DB::table('animais')->where('id', $sumido->id)->value('status'));
        $this->assertSame('3355', DB::table('animais')->where('id', $sumido->id)->value('identificacao'));
    }

    // ---- como a identificação é gravada e comparada (LC2.30) -----------------------------------------------

    public function test_grava_sem_espacos_nas_pontas_junta_os_do_meio_e_compara_sem_ligar_para_maiusculas(): void
    {
        $dona = $this->animal(['identificacao' => 'AB 2041']);
        $outra = $this->animal();
        $foto = $this->fotografia();

        // "ab   2041" é o mesmo brinco de "AB 2041": a recusa sai antes do UNIQUE
        $this->corrigir($outra->id, ['identificacao' => '  ab   2041 '], 'brinco-caixa')->assertStatus(422);
        $this->assertSame($foto, $this->fotografia());

        $this->corrigir($outra->id, ['identificacao' => '  CD   3050  '], 'brinco-limpo')->assertSuccessful(); // controle
        $this->assertSame('CD 3050', DB::table('animais')->where('id', $outra->id)->value('identificacao'));
        $this->assertSame('AB 2041', DB::table('animais')->where('id', $dona->id)->value('identificacao'), 'o outro não muda');

        // mais de 40 caracteres: recusa; a vazia vale nula
        $this->corrigir($outra->id, ['identificacao' => str_repeat('7', 41)], 'brinco-longo')->assertStatus(422);
        $this->corrigir($outra->id, ['identificacao' => '   '], 'brinco-vazio')->assertSuccessful();
        $this->assertNull(DB::table('animais')->where('id', $outra->id)->value('identificacao'));
    }

    // ---- o reenvio e o acesso -------------------------------------------------------------------------

    public function test_o_reenvio_da_mesma_chave_nao_grava_duas_vezes_nem_recusa_como_repetido(): void
    {
        $animal = $this->animal();
        $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-reenvio')->assertSuccessful();
        $foto = $this->fotografia();

        $segunda = $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-reenvio');

        $segunda->assertSuccessful();
        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_a_identificacao_de_outra_fazenda_nao_aparece_na_lista_nem_na_busca(): void
    {
        $vizinha = $this->outraFazenda();
        $deles = $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal(['identificacao' => '2050']);
        $estranha = $this->umaSegundaPessoa('carla@fora.com', []);

        $busca = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2041")->assertOk();
        $this->assertSame([], $busca->json('animais'), 'o brinco da outra fazenda não aparece na nossa busca');
        $this->auth()->getJson("/api/animais?fazenda_id={$vizinha}")->assertStatus(422);
        $this->comoPessoa($estranha)->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2050")->assertStatus(422);
        $this->auth()->getJson("/api/animais/{$deles->id}?fazenda_id={$this->fazenda}")->assertStatus(422);
        $this->assertNotNull($nossa->id);
    }

    public function test_a_identificacao_da_outra_fazenda_nao_aparece_na_frase_da_recusa(): void
    {
        // a frase "O brinco X já é de…" só cita o animal da própria fazenda: o da vizinha nem conta como repetido
        $vizinha = $this->outraFazenda();
        $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal();

        $this->corrigir($nossa->id, ['identificacao' => '2041'], 'brinco-vizinha')->assertSuccessful();

        $this->assertCount(2, Animal::where('identificacao', '2041')->get());
    }
}
