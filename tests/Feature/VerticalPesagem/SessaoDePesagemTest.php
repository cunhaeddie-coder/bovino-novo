<?php

namespace Tests\Feature\VerticalPesagem;

use App\Models\Animal;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\MorteService;
use App\Services\PesagemService;
use App\Support\Rebanho\FatoQueSegura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalPesagem\Concerns\PreparaPesagem;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (DE17, LP1 a LP3, LP6, LP8, LP12): a pesagem nasce numa sessão. Escrito antes do código (E4-A4.01), tem de
 * falhar no código de hoje (a rota `POST /api/pesagens` e a tabela `sessoes_pesagem` ainda não são usadas pelo serviço).
 *
 * Contrato escolhido (a E4-A4.04 e a E4-A4.07 seguem):
 *  - `PesagemService::registrarSessao($usuarioId, $fazendaId, array $dados)`: `$dados` é o corpo do pedido sem o `fazenda_id`
 *    (`modo`, `lote_id`, `data`, `chave_idempotencia`, `pesagens` ou `peso_total` e `quantidade`). Devolve
 *    `['reenvio_detectado' => bool, 'sessao' => SessaoPesagem, 'pesagens' => Collection<Pesagem>]`. O `registrar` de hoje vira o
 *    atalho (LP1) e devolve o mesmo que devolvia (`reenvio_detectado`, `pesagem`).
 *  - `DesfazerPesagemService::desfazer($usuarioId, $fazendaId, $sessaoId, $chave, ?$motivo)`, tipo `sessao_pesagem` em `desfazeres`,
 *    evento `pesagem_desfeita`, devolve `reenvio_detectado`, `desfazer` e `sessao`.
 *  - A chave de cada pesagem é `{chave da sessão}:animal-{id}`. A `data_pesagem` é o dia escolhido com a hora do relógio da fazenda.
 * Pesos, totais e quantidades diferentes entre si (R3).
 */
class SessaoDePesagemTest extends TestCase
{
    use PreparaPesagem;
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

    // ---- o curral (LP2) -----------------------------------------------------------------------

    public function test_o_curral_grava_a_sessao_e_um_peso_por_animal(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        [$a, $b, $c] = $this->bovinos(3);
        $lote = $this->lote('Garrotes do Açude', [$a, $b]);
        $antes = $this->retratoDaPesagem();

        $resposta = $this->pesar([$a => 312.5, $b => 287.25, $c => 341], '2026-12-05', $lote, 'curral-do-dia');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('sessao.modo', 'curral');
        $sessao = DB::table('sessoes_pesagem')->sole();
        $resposta->assertJsonPath('sessao.id', $sessao->id);
        $this->assertSame($this->fazenda, (int) $sessao->fazenda_id);
        $this->assertSame($lote, (int) $sessao->lote_id);
        $this->assertSame('2026-12-05', substr((string) $sessao->data, 0, 10));
        $this->assertSame('curral', $sessao->modo);
        $this->assertNull($sessao->peso_total);
        $this->assertNull($sessao->quantidade);
        $this->assertNull($sessao->compra_id);
        $this->assertSame($this->usuarioId, (int) $sessao->usuario_id);
        $this->assertNull($sessao->validado_por, 'LP12: quem preenche é o pacote 7');
        $this->assertSame('curral-do-dia', $sessao->chave_idempotencia);

        $pesagens = DB::table('pesagens')->orderBy('animal_id')->get();
        $this->assertCount(3, $pesagens);
        foreach ([$a => '312.50', $b => '287.25', $c => '341.00'] as $animal => $peso) {
            $p = $pesagens->firstWhere('animal_id', $animal);
            $this->assertSame($peso, number_format((float) $p->peso, 2, '.', ''));
            $this->assertSame((int) $sessao->id, (int) $p->sessao_pesagem_id);
            $this->assertEquals(0, $p->media);
            $this->assertSame("curral-do-dia:animal-{$animal}", $p->chave_idempotencia);
            $this->assertSame('2026-12-05 12:00:00', substr((string) $p->data_pesagem, 0, 19), 'o dia escolhido com a hora do relógio da fazenda (DAr11)');
            $this->assertDatabaseHas('eventos_dominio', ['tipo' => 'pesagem_registrada', 'chave_idempotencia' => "curral-do-dia:animal-{$animal}:evento", 'usuario_id' => $this->usuarioId]);
        }

        $depois = $this->retratoDaPesagem();
        $this->assertSame($antes['sessoes_pesagem'] + 1, $depois['sessoes_pesagem']);
        $this->assertSame($antes['pesagens'] + 3, $depois['pesagens']);
        $this->assertSame($antes['_animais'], $depois['_animais'], 'o lote do curral é só o rótulo: nenhum animal muda de lote');
    }

    public function test_o_reenvio_pela_mesma_chave_vale_uma_sessao(): void
    {
        [$a, $b] = $this->bovinos(2);
        $primeira = $this->pesar([$a => 301.5, $b => 322.75], null, null, 'curral-reenvio');
        $primeira->assertStatus(201);
        $antes = $this->retratoDaPesagem();

        $segunda = $this->pesar([$a => 301.5, $b => 322.75], null, null, 'curral-reenvio');

        $segunda->assertStatus(200);
        $segunda->assertJsonPath('reenvio_detectado', true);
        $segunda->assertJsonPath('sessao.id', $primeira->json('sessao.id'));
        $this->assertSame($antes, $this->retratoDaPesagem());
    }

    public function test_o_animal_de_outro_lote_e_o_sem_lote_entram_na_sessao_do_lote_escolhido(): void
    {
        [$doLote, $deOutro, $semLote] = $this->bovinos(3);
        $escolhido = $this->lote('Garrotes leves', [$doLote]);
        $outro = $this->lote('Garrotes pesados', [$deOutro]);

        $this->pesar([$doLote => 281.5, $deOutro => 355.25, $semLote => 300.75], null, $escolhido)->assertStatus(201);

        $this->assertSame(3, DB::table('pesagens')->count());
        $this->assertSame($escolhido, (int) DB::table('sessoes_pesagem')->sole()->lote_id);
        $this->assertSame($outro, (int) Animal::findOrFail($deOutro)->lote_id, 'o animal fica no lote dele (DE17)');
        $this->assertNull(Animal::findOrFail($semLote)->lote_id);
    }

    public function test_o_curral_sem_lote_e_o_animais_sem_lote(): void
    {
        [$a] = $this->bovinos(1);

        $this->pesar([$a => 266.0], null, null)->assertStatus(201);

        $this->assertNull(DB::table('sessoes_pesagem')->sole()->lote_id);
    }

    public function test_o_dia_de_hoje_entra_e_o_do_dia_2000_kg_tambem(): void
    {
        [$a, $b] = $this->bovinos(2);

        $this->pesar([$a => 2000, $b => 0.01], $this->hojeDaFazenda())->assertStatus(201);

        $this->assertSame(2, DB::table('pesagens')->count());
    }

    public function test_as_recusas_da_lp2_com_as_frases_da_fpe1(): void
    {
        [$a, $b] = $this->bovinos(2);
        $a = Animal::findOrFail($a);
        $rotuloA = "O garrote nº {$a->id}";

        $this->recusaSemEfeito(fn () => $this->pesar([], null, null, 'sem-ninguem'), 'Pese ao menos um animal antes de terminar.');
        $this->recusaSemEfeito(fn () => $this->pesar([$a->id => 0, $b => 300], null, null, 'peso-zero'), 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->recusaSemEfeito(fn () => $this->pesar([$a->id => 310, $b => -5.5], null, null, 'peso-negativo'), 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->recusaSemEfeito(fn () => $this->pesar([$a->id => 310, $b => 2000.01], null, null, 'peso-demais'), 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->recusaSemEfeito(
            fn () => $this->auth()->postJson('/api/pesagens', [
                'fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'data' => $this->hojeDaFazenda(), 'chave_idempotencia' => 'repetido',
                'pesagens' => [['animal_id' => $a->id, 'peso' => 311], ['animal_id' => $b, 'peso' => 322], ['animal_id' => $a->id, 'peso' => 333]],
            ]),
            "{$rotuloA} aparece duas vezes nesta pesagem."
        );
    }

    public function test_mais_de_2000_animais_e_recusado_e_2000_passa(): void
    {
        $agora = now();
        $linhas = [];
        for ($i = 0; $i < 2001; $i++) {
            $linhas[] = ['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1000 + $i, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'jovem', 'data_entrada' => $this->diaAtras(60), 'created_at' => $agora, 'updated_at' => $agora];
        }
        foreach (array_chunk($linhas, 500) as $parte) {
            DB::table('animais')->insert($parte);
        }
        $ids = DB::table('animais')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(2001, $ids);

        $this->recusaSemEfeito(
            fn () => $this->pesar(array_combine($ids, array_map(fn ($i) => 200 + ($i % 300) + 0.5, array_keys($ids))), null, null, 'dois-mil-e-um'),
            'Uma pesagem tem no máximo 2.000 animais.'
        );

        $dois_mil = array_slice($ids, 0, 2000);
        $this->pesar(array_combine($dois_mil, array_map(fn ($i) => 200 + ($i % 300) + 0.5, array_keys($dois_mil))), null, null, 'dois-mil')->assertStatus(201);
        $this->assertSame(2000, DB::table('pesagens')->count());
    }

    public function test_a_data_e_obrigatoria_e_nao_passa_de_hoje(): void
    {
        [$a] = $this->bovinos(1);

        $this->recusaSemEfeito(fn () => $this->pesar([$a => 310], $this->diaAtras(-1), null, 'amanha'), 'A data não pode ser depois de hoje.');
        $this->recusaSemEfeito(
            fn () => $this->auth()->postJson('/api/pesagens', ['fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'chave_idempotencia' => 'sem-data', 'pesagens' => [['animal_id' => $a, 'peso' => 310]]]),
            'Informe a data.'
        );
    }

    public function test_o_lote_desfeito_e_recusado_com_a_frase_da_fpe1(): void
    {
        [$a, $b] = $this->bovinos(2);
        $lote = $this->lote('Garrotes leves', [$a]);
        $this->desfazerOLote($lote);

        $frase = "O lote Garrotes leves foi desfeito em {$this->br($this->hojeDaFazenda())}. Escolha outro lote.";
        $this->recusaSemEfeito(fn () => $this->pesar([$b => 310.5], null, $lote, 'lote-desfeito'), $frase);
    }

    public function test_o_animal_ou_o_lote_de_outra_fazenda_recebe_a_resposta_do_inexistente(): void
    {
        [$meu] = $this->bovinos(1);
        $outra = $this->outraFazendaDoTitular();
        $deFora = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 1999, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'jovem', 'data_entrada' => $this->diaAtras(60)])->id;
        $antes = $this->retratoDaPesagem();

        $animalDeFora = $this->pesar([$meu => 300, $deFora => 310], null, null, 'animal-de-fora');
        $animalInexistente = $this->pesar([$meu => 300, 987654 => 310], null, null, 'animal-inexistente');

        $animalDeFora->assertStatus(422);
        $animalInexistente->assertStatus(422);
        $this->assertSame($animalInexistente->json('mensagem'), $animalDeFora->json('mensagem'));

        $loteDeFora = Lote::create(['fazenda_id' => $outra, 'nome' => 'Lote de lá'])->id;
        $r1 = $this->pesar([$meu => 300], null, $loteDeFora, 'lote-de-fora');
        $r2 = $this->pesar([$meu => 300], null, 987654, 'lote-inexistente');
        $r1->assertStatus(422);
        $this->assertSame($r2->json('mensagem'), $r1->json('mensagem'));

        $this->assertSame($antes, $this->retratoDaPesagem(), 'nenhuma das recusas grava');
    }

    public function test_um_animal_com_problema_nao_deixa_gravar_nenhum_dos_outros(): void
    {
        [$a, $b, $c] = $this->bovinos(3);
        Animal::where('id', $b)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(10)]);
        $antes = $this->retratoDaPesagem();

        $resposta = $this->pesar([$a => 301, $b => 302.5, $c => 303], $this->diaAtras(2), null, 'um-fora');

        $resposta->assertStatus(422);
        $this->assertSame($antes, $this->retratoDaPesagem());
        $this->assertSame(0, DB::table('sessoes_pesagem')->count(), 'nem a sessão fica');
    }

    public function test_chave_que_falta_campo_desconhecido_e_quem_nao_opera(): void
    {
        [$a] = $this->bovinos(1);
        $corpo = ['fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'data' => $this->hojeDaFazenda(), 'pesagens' => [['animal_id' => $a, 'peso' => 310]]];

        $this->auth()->postJson('/api/pesagens', $corpo)->assertStatus(422);
        $this->auth()->postJson('/api/pesagens', $corpo + ['chave_idempotencia' => 'campo', 'quantidade' => 3])->assertStatus(422);
        $this->auth()->postJson('/api/pesagens', ['modo' => 'sorteio', 'chave_idempotencia' => 'modo'] + $corpo)->assertStatus(422);

        $estranha = app(AuthService::class)->registrar('Mariazinha', 'maria@outra.com', null, 'senha123');
        $token = Usuario::find($estranha->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/pesagens', $corpo + ['chave_idempotencia' => 'sem-papel'])->assertStatus(422);

        $this->assertSame(0, DB::table('sessoes_pesagem')->count());
    }

    // ---- a média (LP3, LP4) ---------------------------------------------------------------------

    public function test_a_media_grava_o_total_dividido_em_cada_animal_com_a_marca(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $animais = $this->bovinos(3);
        $lote = $this->lote('Garrotes do Açude', $animais);
        $fora = $this->bovino();
        $outroLote = $this->lote('Garrotes de fora', [$fora->id]);
        $vendido = $this->bovino(['lote_id' => $lote]);
        Animal::where('id', $vendido->id)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(20)]);

        $resposta = $this->pesarPelaMedia($lote, '1250.00', 3, '2026-12-04', 'media-do-lote');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('sessao.modo', 'media');
        $sessao = DB::table('sessoes_pesagem')->sole();
        $this->assertSame('media', $sessao->modo);
        $this->assertSame($lote, (int) $sessao->lote_id);
        $this->assertSame('1250.00', number_format((float) $sessao->peso_total, 2, '.', ''), 'o total como foi digitado');
        $this->assertSame(3, (int) $sessao->quantidade);
        $this->assertSame('2026-12-04', substr((string) $sessao->data, 0, 10));
        $pesagens = DB::table('pesagens')->get();
        $this->assertCount(3, $pesagens);
        foreach ($pesagens as $p) {
            $this->assertSame('416.67', number_format((float) $p->peso, 2, '.', ''), 'round(1250 / 3, 2)');
            $this->assertEquals(1, $p->media);
            $this->assertSame((int) $sessao->id, (int) $p->sessao_pesagem_id);
            $this->assertSame('2026-12-04 12:00:00', substr((string) $p->data_pesagem, 0, 19));
        }
        $this->assertEqualsCanonicalizing($animais, $pesagens->pluck('animal_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame($outroLote, (int) Animal::findOrFail($fora->id)->lote_id);
        $this->assertSame(0, DB::table('pesagens')->where('animal_id', $vendido->id)->count(), 'o vendido do lote não conta (LP3)');
    }

    public function test_a_media_so_conta_os_ativos_e_cada_conta_usa_seu_total(): void
    {
        $quatro = $this->bovinos(4);
        $lote = $this->lote('Garrotes quatro', $quatro);
        $this->pesarPelaMedia($lote, 1480, 4, null, 'media-quatro')->assertStatus(201);
        $this->assertSame(['370.00'], DB::table('pesagens')->pluck('peso')->map(fn ($p) => number_format((float) $p, 2, '.', ''))->unique()->values()->all());

        $sete = $this->bovinos(7);
        $outro = $this->lote('Garrotes sete', $sete);
        $this->pesarPelaMedia($outro, '2000.00', 7, null, 'media-sete')->assertStatus(201);
        $this->assertSame(7, DB::table('pesagens')->whereIn('animal_id', $sete)->where('peso', 285.71)->count(), 'round(2000 / 7, 2) = 285,71');
    }

    public function test_a_quantidade_diferente_da_dos_ativos_e_recusada_com_a_frase_da_de17(): void
    {
        $animais = $this->bovinos(3);
        $lote = $this->lote('Garrotes', $animais);
        Animal::where('id', $animais[2])->update(['status' => 'morto', 'data_saida' => $this->diaAtras(5)]);

        $this->recusaSemEfeito(fn () => $this->pesarPelaMedia($lote, 900, 3, null, 'media-quantia'), 'O lote Garrotes tem 2 animais hoje. Confira a quantidade.');
        $this->recusaSemEfeito(fn () => $this->pesarPelaMedia($lote, 900, 5, null, 'media-quantia-2'), 'O lote Garrotes tem 2 animais hoje. Confira a quantidade.');
    }

    public function test_o_lote_sem_animal_ativo_e_o_lote_desfeito_sao_recusados(): void
    {
        [$a, $b] = $this->bovinos(2);
        $vazio = $this->lote('Garrotes leves', [$a]);
        Animal::where('id', $a)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(3)]);
        $desfeito = $this->lote('Garrotes pesados', [$b]);
        $this->desfazerOLote($desfeito);

        $this->recusaSemEfeito(fn () => $this->pesarPelaMedia($vazio, 300, 1, null, 'media-vazio'), 'O lote Garrotes leves não tem nenhum animal agora.');
        $this->recusaSemEfeito(
            fn () => $this->pesarPelaMedia($desfeito, 300, 1, null, 'media-desfeito'),
            "O lote Garrotes pesados foi desfeito em {$this->br($this->hojeDaFazenda())}. Escolha outro lote."
        );
    }

    public function test_a_media_pede_lote_data_total_e_quantidade_validos(): void
    {
        $lote = $this->lote('Garrotes', $this->bovinos(2));
        $base = ['fazenda_id' => $this->fazenda, 'modo' => 'media', 'lote_id' => $lote, 'data' => $this->hojeDaFazenda(), 'peso_total' => 640, 'quantidade' => 2, 'chave_idempotencia' => 'media-base'];

        $this->auth()->postJson('/api/pesagens', array_merge($base, ['lote_id' => null, 'chave_idempotencia' => 'm1']))->assertStatus(422);
        $this->auth()->postJson('/api/pesagens', array_merge($base, ['peso_total' => 0, 'chave_idempotencia' => 'm2']))->assertStatus(422);
        $this->auth()->postJson('/api/pesagens', array_merge($base, ['quantidade' => 0, 'chave_idempotencia' => 'm3']))->assertStatus(422);
        $this->auth()->postJson('/api/pesagens', array_merge($base, ['data' => $this->diaAtras(-1), 'chave_idempotencia' => 'm4']))->assertStatus(422)
            ->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->auth()->postJson('/api/pesagens', array_merge($base, ['pesagens' => [['animal_id' => 1, 'peso' => 300]], 'chave_idempotencia' => 'm5']))->assertStatus(422);

        $this->assertSame(0, DB::table('sessoes_pesagem')->count());
    }

    public function test_o_reenvio_da_media_vale_uma_sessao(): void
    {
        $lote = $this->lote('Garrotes', $this->bovinos(3));
        $this->pesarPelaMedia($lote, 957.3, 3, null, 'media-reenvio')->assertStatus(201);
        $antes = $this->retratoDaPesagem();

        $this->pesarPelaMedia($lote, 957.3, 3, null, 'media-reenvio')->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $this->assertSame($antes, $this->retratoDaPesagem());
    }

    // ---- a INV-072 em cada pesagem (DE6) -----------------------------------------------------------

    public function test_a_inv_072_vale_em_cada_animal_do_curral_e_a_frase_e_a_do_menor_numero(): void
    {
        [$ok, $saiu, $chegouDepois, $desfeito] = $this->bovinos(4);
        Animal::where('id', $saiu)->update(['status' => 'vendido', 'data_saida' => $this->diaAtras(5)]);
        Animal::where('id', $chegouDepois)->update(['data_entrada' => $this->diaAtras(1)]);
        Animal::where('id', $desfeito)->update(['status' => 'desfeito', 'data_saida' => $this->diaAtras(3)]);

        $this->recusaSemEfeito(
            fn () => $this->pesar([$ok => 300, $saiu => 310, $chegouDepois => 320], $this->diaAtras(2), null, 'inv-1'),
            "O garrote nº {$saiu} saiu do rebanho em {$this->br($this->diaAtras(5))}. A data não pode ser depois disso."
        );
        $this->recusaSemEfeito(
            fn () => $this->pesar([$ok => 300, $chegouDepois => 320], $this->diaAtras(2), null, 'inv-2'),
            "O garrote nº {$chegouDepois} chegou à fazenda em {$this->br($this->diaAtras(1))}. A data não pode ser antes disso."
        );
        $this->recusaSemEfeito(
            fn () => $this->pesar([$ok => 300, $desfeito => 320], $this->diaAtras(2), null, 'inv-3'),
            "O garrote nº {$desfeito} não está no rebanho: a entrada dele foi desfeita em {$this->br($this->diaAtras(3))}."
        );

        // o dia da saída ainda vale
        $this->pesar([$saiu => 311.5], $this->diaAtras(5), null, 'inv-do-dia')->assertStatus(201);
    }

    public function test_a_inv_072_vale_na_media_e_a_data_antes_da_chegada_e_recusada(): void
    {
        [$a, $b] = $this->bovinos(2);
        Animal::where('id', $b)->update(['data_entrada' => $this->diaAtras(4)]);
        $lote = $this->lote('Garrotes', [$a, $b]);

        $this->recusaSemEfeito(
            fn () => $this->pesarPelaMedia($lote, 640, 2, $this->diaAtras(6), 'media-inv'),
            "O garrote nº {$b} chegou à fazenda em {$this->br($this->diaAtras(4))}. A data não pode ser antes disso."
        );
    }

    // ---- o atalho (LP1) ------------------------------------------------------------------------------

    public function test_o_registrar_de_hoje_vira_uma_sessao_de_um_animal_com_a_chave_do_pedido(): void
    {
        [$a] = $this->bovinos(1);

        $r = app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $a, 287.5, $this->diaAtras(1).' 08:00:00', 'atalho-1');

        $this->assertFalse($r['reenvio_detectado']);
        $sessao = DB::table('sessoes_pesagem')->sole();
        $this->assertSame('curral', $sessao->modo);
        $this->assertNull($sessao->lote_id);
        $this->assertSame('atalho-1', $sessao->chave_idempotencia, 'a chave do pedido na sessão');
        $this->assertSame('atalho-1', $r['pesagem']->chave_idempotencia, 'e na pesagem');
        $this->assertSame((int) $sessao->id, (int) DB::table('pesagens')->sole()->sessao_pesagem_id);
        $this->assertSame($this->diaAtras(1), substr((string) $sessao->data, 0, 10));

        $reenvio = app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $a, 287.5, $this->diaAtras(1).' 08:00:00', 'atalho-1');
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame(1, DB::table('sessoes_pesagem')->count());
    }

    public function test_o_registrar_lote_some_do_servico(): void
    {
        $this->assertFalse(method_exists(PesagemService::class, 'registrarLote'), 'LP1: nenhuma rota o chamava');
        $this->assertTrue(method_exists(PesagemService::class, 'registrarSessao'));
    }

    // ---- o desfazer da sessão (LP6, LP8) -----------------------------------------------------------------

    public function test_desfazer_a_sessao_grava_a_linha_e_o_evento_e_nada_mais_muda(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        [$a, $b] = $this->bovinos(2);
        $this->pesar([$a => 301.5, $b => 322.25], '2026-12-05', null, 'curral-a-desfazer')->assertStatus(201);
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');
        $sessaoAntes = (array) DB::table('sessoes_pesagem')->where('id', $sessao)->first();
        $pesagensAntes = DB::table('pesagens')->orderBy('id')->get()->all();
        $antes = $this->retratoDaPesagem();

        $resposta = $this->desfazerSessao($sessao, 'desfaz-sessao-1', ['motivo' => 'Peso lançado no lote errado']);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('desfazer.tipo', 'sessao_pesagem');
        $linha = DB::table('desfazeres')->sole();
        $this->assertSame('sessao_pesagem', $linha->tipo);
        $this->assertSame($sessao, (int) $linha->registro_id);
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame($this->usuarioId, (int) $linha->usuario_id);
        $this->assertSame('Peso lançado no lote errado', $linha->motivo);
        $this->assertSame('desfaz-sessao-1', $linha->chave_idempotencia);
        $evento = DB::table('eventos_dominio')->where('tipo', 'pesagem_desfeita')->sole();
        $this->assertSame('desfaz-sessao-1:evento', $evento->chave_idempotencia);
        $this->assertSame($this->usuarioId, (int) $evento->usuario_id);
        $payload = json_decode((string) $evento->payload, true);
        $this->assertSame($sessao, $payload['sessao_id']);
        $this->assertSame((int) $linha->id, $payload['desfazer_id']);

        $this->assertSame($sessaoAntes, (array) DB::table('sessoes_pesagem')->where('id', $sessao)->first(), 'a sessão não muda (INV-026)');
        $this->assertEquals($pesagensAntes, DB::table('pesagens')->orderBy('id')->get()->all(), 'as pesagens não mudam');
        $depois = $this->retratoDaPesagem();
        $this->assertSame($antes['desfazeres'] + 1, $depois['desfazeres']);
        $this->assertSame($antes['eventos_dominio'] + 1, $depois['eventos_dominio']);
        $this->assertSame($antes['pesagens'], $depois['pesagens']);
        $this->assertSame($antes['_animais'], $depois['_animais']);
    }

    public function test_o_reenvio_o_ja_desfeita_e_a_chave_que_falta(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5], null, null, 'curral-uma-vez')->assertStatus(201);
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');
        $primeira = $this->desfazerSessao($sessao, 'desfaz-1');
        $primeira->assertStatus(201);

        $this->desfazerSessao($sessao, 'desfaz-1')->assertStatus(200)->assertJsonPath('reenvio_detectado', true)->assertJsonPath('desfazer.id', $primeira->json('desfazer.id'));
        $this->desfazerSessao($sessao, 'desfaz-2')->assertStatus(422);
        $this->auth()->postJson("/api/pesagens/{$sessao}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);
        $this->desfazerSessao($sessao, 'desfaz-3', ['quantidade' => 3])->assertStatus(422);

        $this->assertSame(1, DB::table('desfazeres')->count());
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'pesagem_desfeita')->count());
    }

    public function test_a_sessao_de_outra_fazenda_e_a_que_nao_existe_dao_a_mesma_resposta(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5], null, null, 'curral-de-dentro')->assertStatus(201);
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');
        $outra = $this->outraFazendaDoTitular();

        $deFora = $this->desfazerSessao($sessao, 'desfaz-de-fora', [], $outra);
        $inexistente = $this->desfazerSessao(987654, 'desfaz-inexistente');

        $deFora->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $deFora->json('mensagem'));
        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    public function test_nada_segura_o_desfazer_da_sessao(): void
    {
        [$a, $b] = $this->bovinos(2);
        $this->pesar([$a => 301.5, $b => 322.25], $this->diaAtras(10), null, 'curral-antigo')->assertStatus(201);
        $antiga = (int) DB::table('sessoes_pesagem')->value('id');
        $this->pesar([$a => 330.75], $this->diaAtras(3), null, 'curral-novo')->assertStatus(201);
        app(MorteService::class)->registrar($this->usuarioId, $this->fazenda, [$b], 'raio', $this->diaAtras(2).' 09:00:00', 'morte-do-b');

        $this->desfazerSessao($antiga)->assertStatus(201);

        $this->assertSame(1, DB::table('desfazeres')->count());
    }

    public function test_a_pesagem_desfeita_some_do_fato_que_segura_e_da_saida(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5], $this->diaAtras(4), null, 'curral-que-segura')->assertStatus(201);
        $sessao = (int) DB::table('sessoes_pesagem')->value('id');
        $pesagem = (int) DB::table('pesagens')->value('id');
        $fato = ['tipo' => 'pesagem', 'id' => $pesagem, 'animal_id' => $a, 'data' => $this->diaAtras(4)];

        $this->assertSame($fato, FatoQueSegura::primeiro([$a], $this->diaAtras(10)), 'LP8: o fato continua {tipo, id, animal_id, data}');
        $this->assertSame($fato, FatoQueSegura::primeiro([$a], $this->diaAtras(10), [], FatoQueSegura::DA_SAIDA));
        $this->recusaSemEfeito(
            fn () => $this->auth()->postJson('/api/mortes', ['fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'animal_ids' => [$a], 'causa' => 'raio', 'data' => $this->diaAtras(6), 'chave_idempotencia' => 'morte-antes']),
            "O garrote nº {$a} foi pesado em {$this->br($this->diaAtras(4))}. A data não pode ser antes disso."
        );

        $this->desfazerSessao($sessao)->assertStatus(201);

        $this->assertNull(FatoQueSegura::primeiro([$a], $this->diaAtras(10)));
        $this->assertNull(FatoQueSegura::primeiro([$a], $this->diaAtras(10), [], FatoQueSegura::DA_SAIDA));
        $this->auth()->postJson('/api/mortes', ['fazenda_id' => $this->fazenda, 'tipo' => 'morte', 'animal_ids' => [$a], 'causa' => 'raio', 'data' => $this->diaAtras(6), 'chave_idempotencia' => 'morte-antes-2'])->assertStatus(201);
    }

    public function test_desfazer_uma_sessao_nao_solta_a_pesagem_de_outra_do_mesmo_animal(): void
    {
        [$a] = $this->bovinos(1);
        $this->pesar([$a => 301.5], $this->diaAtras(4), null, 'curral-um')->assertStatus(201);
        $this->pesar([$a => 309.0], $this->diaAtras(3), null, 'curral-dois')->assertStatus(201);
        $primeira = (int) DB::table('sessoes_pesagem')->where('chave_idempotencia', 'curral-um')->value('id');
        $segundaPesagem = (int) DB::table('pesagens')->where('chave_idempotencia', "curral-dois:animal-{$a}")->value('id');

        $this->desfazerSessao($primeira)->assertStatus(201);

        $fato = FatoQueSegura::primeiro([$a], $this->diaAtras(10));
        $this->assertSame($segundaPesagem, $fato['id']);
    }

    public function test_o_gerente_desfaz_e_registra(): void
    {
        [$a] = $this->bovinos(1);
        $gerente = app(AuthService::class)->registrar('Eddie', 'eddie@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $gerente->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $token = Usuario::find($gerente->id)->createToken('teste')->plainTextToken;
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/pesagens', [
            'fazenda_id' => $this->fazenda, 'modo' => 'curral', 'lote_id' => null, 'data' => $this->hojeDaFazenda(), 'chave_idempotencia' => 'do-gerente',
            'pesagens' => [['animal_id' => $a, 'peso' => 299.5]],
        ])->assertStatus(201);

        $this->assertSame($gerente->id, (int) DB::table('sessoes_pesagem')->sole()->usuario_id);
    }

    public function test_o_total_da_media_que_arredonda_para_zero_e_recusado_com_a_frase_da_faixa(): void
    {
        $lote = $this->lote('Garrotes tres', $this->bovinos(3));

        $this->recusaSemEfeito(fn () => $this->pesarPelaMedia($lote, '0.01', 3, null, 'media-zero'), 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
        $this->recusaSemEfeito(fn () => $this->pesarPelaMedia($lote, '6001', 3, null, 'media-demais'), 'O peso tem de ser maior que zero e no máximo 2.000 kg.');
    }
}
