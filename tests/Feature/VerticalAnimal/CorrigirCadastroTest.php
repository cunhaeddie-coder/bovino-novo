<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Desfazer;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\EventoSaudeService;
use App\Services\MarcacaoCioService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\TransferenciaFazendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB6, desenho 9): "Corrigir o cadastro" na ficha. Corrige o sexo, a raça e a mãe, cada correção
 * com o valor de antes, quem e quando na aba Histórico. A categoria, a finalidade e o custo não se corrigem aqui. O sexo
 * não se corrige quando o animal já tem cio, prenhez, parto ou a marca de touro, e a recusa diz qual fato segura
 * (a frase do desenho 9). A correção não tem desfazer e não segura o desfazer de nada (DE5). Escritos antes do código
 * (E4-A2.04): hoje falham porque a rota `POST /api/animais/{animal}/corrigir-cadastro` não existe.
 * Valores diferentes em tudo (R3); os dias saem de `HojeDaFazenda`.
 *
 * A rota e o corpo (só os campos que mudam; `mae_id` nulo tira a mãe) estão fixados na LC2.1 e na LC2.27;
 * o molde é o da `NomeDoAnimalService`.
 */
class CorrigirCadastroTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    // ---- a raça, o sexo e a mãe, com o valor de antes no histórico -------------------------------

    public function test_corrige_a_raca_e_o_historico_guarda_o_antes_quem_e_quando(): void
    {
        $nelore = $this->animal(['nome' => 'Mimosa']);
        $outra = $this->animal(['raca' => 'Nelore']);
        $fora = $this->fotografia();
        $eventos = $this->eventos();
        $antes = DB::table('animais')->where('id', $nelore->id)->first();

        $resposta = $this->corrigir($nelore->id, ['raca' => 'Girolando', 'motivo' => 'Foi lançada como Nelore'], 'corrige-raca');

        $resposta->assertSuccessful();
        $resposta->assertJsonPath('reenvio_detectado', false);
        $depois = DB::table('animais')->where('id', $nelore->id)->first();
        $this->assertSame('Girolando', $depois->raca);
        foreach (['sexo', 'categoria', 'finalidade', 'custo_aquisicao', 'status', 'nome', 'lote_id', 'mae_id', 'data_entrada'] as $campo) {
            $this->assertEquals($antes->{$campo}, $depois->{$campo}, "o {$campo} não muda");
        }
        $this->assertSame('Nelore', DB::table('animais')->where('id', $outra->id)->value('raca'), 'o outro animal não muda');

        $correcoes = $this->correcoesDe($nelore->id);
        $this->assertCount(1, $correcoes['itens']);
        $this->assertSame(['raca' => 'Nelore'], $correcoes['antes']);
        $this->assertSame(['raca' => 'Girolando'], $correcoes['depois']);
        $this->assertSame('Bruno Costa', $correcoes['itens'][0]['por']);
        $this->assertSame($this->dia(0), $correcoes['itens'][0]['data']);
        $this->assertSame('Foi lançada como Nelore', $correcoes['itens'][0]['motivo'], 'o motivo vem na linha do histórico (LC2.27)');
        $this->assertGreaterThan($eventos, $this->eventos(), 'a correção vira evento (INV-010)');
        $this->assertSame($fora['cadastro'] + 1, DB::table('animal_cadastro_historico')->count());
    }

    public function test_o_reenvio_com_a_mesma_chave_nao_grava_duas_vezes(): void
    {
        $animal = $this->animal();
        $this->corrigir($animal->id, ['raca' => 'Gir'], 'corrige-reenvio')->assertSuccessful();
        $foto = $this->fotografia();

        $segunda = $this->corrigir($animal->id, ['raca' => 'Gir'], 'corrige-reenvio');

        $segunda->assertSuccessful();
        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_so_o_que_mudou_entra_no_historico_e_o_igual_nao_grava_nada(): void
    {
        $animal = $this->animal(['sexo' => 'macho', 'raca' => 'Nelore']);
        $foto = $this->fotografia();

        // LC2.27: a tela manda os campos todos, preenchidos com o que está gravado; o igual não é correção
        $this->corrigir($animal->id, ['sexo' => 'macho', 'raca' => 'Nelore'], 'corrige-igual')->assertSuccessful();
        $this->assertSame($foto['cadastro'], DB::table('animal_cadastro_historico')->count(), 'nada mudou, nada é gravado');

        $this->corrigir($animal->id, ['sexo' => 'macho', 'raca' => 'Brahman', 'identificacao' => '3300'], 'corrige-parte')->assertSuccessful();
        $correcoes = $this->correcoesDe($animal->id);
        $this->assertSame(['raca' => 'Nelore', 'identificacao' => null], $correcoes['antes']);
        $this->assertSame(['raca' => 'Brahman', 'identificacao' => '3300'], $correcoes['depois']);
    }

    public function test_corrige_o_sexo_do_animal_sem_fato_que_dependa_dele(): void
    {
        $garrote = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem']);
        $this->comprarVacina();
        $this->vacinarPeloServico($garrote);

        $this->corrigir($garrote->id, ['sexo' => 'femea'], 'corrige-sexo')->assertSuccessful();

        $this->assertSame('femea', DB::table('animais')->where('id', $garrote->id)->value('sexo'));
        $correcoes = $this->correcoesDe($garrote->id);
        $this->assertSame(['sexo' => 'macho'], $correcoes['antes']);
        $this->assertSame(['sexo' => 'femea'], $correcoes['depois']);
    }

    public function test_o_sexo_so_aceita_macho_ou_femea(): void
    {
        $animal = $this->animal(['sexo' => 'macho']);
        $foto = $this->fotografia();

        $this->corrigir($animal->id, ['sexo' => 'a_sexar'], 'corrige-a-sexar')->assertStatus(422);
        $this->corrigir($animal->id, ['sexo' => 'touro'], 'corrige-touro')->assertStatus(422);

        $this->assertSame($foto, $this->fotografia());
    }

    public function test_corrige_a_mae_poe_e_tira_cada_uma_com_o_valor_de_antes(): void
    {
        $primeira = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $segunda = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $cria = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro']);

        $this->corrigir($cria->id, ['mae_id' => $primeira->id], 'mae-1')->assertSuccessful();
        $this->corrigir($cria->id, ['mae_id' => $segunda->id], 'mae-2')->assertSuccessful();
        $this->corrigir($cria->id, ['mae_id' => null], 'mae-3')->assertSuccessful();

        $this->assertNull(DB::table('animais')->where('id', $cria->id)->value('mae_id'));
        $itens = array_values(array_filter($this->historicoDe($cria->id), fn ($i) => $i['tipo'] === 'cadastro'));
        $this->assertCount(3, $itens);
        // do mais novo ao mais antigo: tirou a segunda, trocou a primeira pela segunda, pôs a primeira
        $this->assertSame([['mae_id' => $segunda->id], ['mae_id' => $primeira->id], ['mae_id' => null]], array_column($itens, 'antes'));
        $this->assertSame([['mae_id' => null], ['mae_id' => $segunda->id], ['mae_id' => $primeira->id]], array_column($itens, 'depois'));
    }

    public function test_a_mae_so_vale_se_for_femea_da_mesma_fazenda_e_nao_o_proprio_animal(): void
    {
        $cria = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        $deOutra = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto'], $this->outraFazenda());
        $foto = $this->fotografia();

        // LC2.29: as frases dessas três recusas estão na FR1; os testes fixam só a recusa sem efeito
        $this->corrigir($cria->id, ['mae_id' => $touro->id], 'mae-macho')->assertStatus(422);
        $this->corrigir($cria->id, ['mae_id' => $deOutra->id], 'mae-de-outra-fazenda')->assertStatus(422);
        $this->corrigir($cria->id, ['mae_id' => $cria->id], 'mae-ela-mesma')->assertStatus(422);
        $this->corrigir($cria->id, ['mae_id' => 987654], 'mae-inexistente')->assertStatus(422);

        $this->assertSame($foto, $this->fotografia());
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $this->corrigir($cria->id, ['mae_id' => $vaca->id], 'mae-certa')->assertSuccessful(); // o controle
    }

    // ---- o sexo recusado (a frase do desenho 9) ---------------------------------------------------

    public function test_o_sexo_nao_se_corrige_com_prenhez_confirmada_com_a_frase_do_desenho_9(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'positivo', 'toque', $this->dia(5).' 09:00:00', 'prenhez-1');
        $foto = $this->fotografia();

        $resposta = $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-prenhez');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "O sexo não se corrige: a vaca nº {$vaca->id} tem uma prenhez confirmada em {$this->br($this->dia(5))}.");
        $this->assertSame($foto, $this->fotografia());
    }

    /** E4-A2.10, ponto 4: a LC2.28 não listava o protocolo; quem tem ou teve protocolo reprodutivo não muda de sexo. */
    public function test_o_sexo_nao_se_corrige_com_protocolo_reprodutivo_e_o_controle_sem_ele_corrige(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], $this->dia(4), 'protocolo-sexo-1');
        $foto = $this->fotografia();

        $resposta = $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-protocolo');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "O sexo não se corrige: a vaca nº {$vaca->id} entrou num protocolo em {$this->br($this->dia(4))}.");
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame('femea', DB::table('animais')->where('id', $vaca->id)->value('sexo'));

        // o controle: a outra, sem protocolo (protocolo de outro animal não conta), corrige
        $this->corrigir($outra->id, ['sexo' => 'macho'], 'corrige-sem-protocolo')->assertSuccessful();
        $this->assertSame('macho', DB::table('animais')->where('id', $outra->id)->value('sexo'));
    }

    /** LC2.39 (RB5, RB6): o fato que veio com o animal na transferência segura o sexo no destino; a frase leva a fazenda de origem. */
    public function test_o_sexo_nao_se_corrige_com_a_prenhez_da_origem_e_o_controle_sem_fato_corrige(): void
    {
        $destino = $this->outraFazendaDoTitular();
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'positivo', 'toque', $this->dia(5).' 09:00:00', 'prenhez-origem');
        $this->transferirPara($destino, [$vaca->id, $outra->id], 'transfere-prenhez');
        $vacaNoDestino = $this->noDestino($vaca->id);
        $outraNoDestino = $this->noDestino($outra->id);
        $foto = $this->fotografia();

        $resposta = $this->corrigir($vacaNoDestino, ['sexo' => 'macho'], 'corrige-destino', $destino);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "O sexo não se corrige: a vaca nº {$vacaNoDestino} tem uma prenhez confirmada na Fazenda Boa Vista em {$this->br($this->dia(5))}.");
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame('femea', DB::table('animais')->where('id', $vacaNoDestino)->value('sexo'));

        // o controle: a mesma transferência, a vaca sem fato na origem, corrige no destino
        $this->corrigir($outraNoDestino, ['sexo' => 'macho'], 'corrige-destino-controle', $destino)->assertSuccessful();
        $this->assertSame('macho', DB::table('animais')->where('id', $outraNoDestino)->value('sexo'));
    }

    /** LC2.39: a cadeia A para B para C: o cio da primeira fazenda segura o sexo na terceira, com o nome da fazenda dele. */
    public function test_o_sexo_nao_se_corrige_com_o_cio_de_duas_transferencias_atras(): void
    {
        $meio = $this->outraFazendaDoTitular();
        $fim = $this->outraFazendaDoTitular();
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, $touro->id, $this->dia(6), 'cio-origem');
        $this->transferirPara($meio, [$vaca->id], 'transfere-a-b', $this->dia(4));
        $noMeio = $this->noDestino($vaca->id);
        app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $meio, $fim, [$noMeio], 'transfere-b-c', $this->dia(2));
        $noFim = $this->noDestino($noMeio);

        $resposta = $this->corrigir($noFim, ['sexo' => 'macho'], 'corrige-no-fim', $fim);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "O sexo não se corrige: a vaca nº {$noFim} teve cio marcado na Fazenda Boa Vista em {$this->br($this->dia(6))}.");
    }

    private function desfeito(string $tipo, int $id): void
    {
        Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => $tipo, 'registro_id' => $id, 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => "desfeito-{$tipo}-{$id}"]);
    }

    /** DE21: o cio, o exame e o protocolo desfeitos não seguram o sexo (a vaca e o rufião). O controle de cada um, sem o desfazer, recusa. */
    public function test_o_cio_o_exame_e_o_protocolo_desfeitos_nao_seguram_o_sexo(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        $cio = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, $touro->id, $this->dia(6).' 06:00:00', 'cio-solto');
        $exame = app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'negativo', 'toque', $this->dia(5).' 09:00:00', 'exame-solto');
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar($this->usuarioId, $this->fazenda, [$vaca->id], $this->dia(4), 'protocolo-solto');
        $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-ainda-preso')->assertStatus(422);
        $this->corrigir($touro->id, ['sexo' => 'femea'], 'corrige-rufiao-preso')->assertStatus(422);

        $this->desfeito('marcacao_cio', $cio['marcacao']->id);
        $this->desfeito('confirmacao_prenhez', $exame['confirmacao']->id);
        $this->desfeito('protocolo_reprodutivo', $protocolo['protocolo']->id);

        $this->corrigir($touro->id, ['sexo' => 'femea'], 'corrige-rufiao-solto')->assertSuccessful();
        $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-vaca-solta')->assertSuccessful();
        $this->assertSame('macho', DB::table('animais')->where('id', $vaca->id)->value('sexo'));
    }

    /** DE21: o cio desfeito na origem também não segura o sexo no destino (LC2.39); o do outro animal segue segurando. */
    public function test_o_cio_desfeito_da_origem_nao_segura_o_sexo_no_destino(): void
    {
        $destino = $this->outraFazendaDoTitular();
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $outra = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        $cioSolto = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, $touro->id, $this->dia(6).' 06:00:00', 'cio-origem-solto');
        app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $outra->id, $touro->id, $this->dia(5).' 06:00:00', 'cio-origem-preso');
        $this->desfeito('marcacao_cio', $cioSolto['marcacao']->id);
        $this->transferirPara($destino, [$vaca->id, $outra->id], 'transfere-cios');

        $this->corrigir($this->noDestino($vaca->id), ['sexo' => 'macho'], 'corrige-destino-solto', $destino)->assertSuccessful();
        $this->corrigir($this->noDestino($outra->id), ['sexo' => 'macho'], 'corrige-destino-preso', $destino)->assertStatus(422);
    }

    private function transferirPara(int $destino, array $animalIds, string $chave, ?string $dia = null): void
    {
        app(TransferenciaFazendaService::class)->transferir($this->usuarioId, $this->fazenda, $destino, $animalIds, $chave, $dia ?? $this->dia(2));
    }

    /** O animal do destino que nasceu do animal da origem. */
    private function noDestino(int $animalDaOrigem): int
    {
        return (int) DB::table('transferencia_animal')->where('animal_origem_id', $animalDaOrigem)->orderByDesc('id')->value('animal_destino_id');
    }

    public function test_o_sexo_nao_se_corrige_com_cio_marcado(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, $touro->id, $this->dia(4), 'cio-1');
        $foto = $this->fotografia();

        $resposta = $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-cio');

        // LC2.28: a frase do cio, do parto e da marca está na FR1; segue o molde da prenhez
        $resposta->assertStatus(422);
        $this->assertStringStartsWith("O sexo não se corrige: a vaca nº {$vaca->id} ", $resposta->json('mensagem'));
        $this->assertStringContainsString($this->br($this->dia(4)), $resposta->json('mensagem'));
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_o_sexo_nao_se_corrige_com_parto(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $cria = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'mae_id' => $vaca->id, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(6)]);
        $foto = $this->fotografia();

        $resposta = $this->corrigir($vaca->id, ['sexo' => 'macho'], 'corrige-parto');

        $resposta->assertStatus(422);
        $this->assertStringStartsWith("O sexo não se corrige: a vaca nº {$vaca->id} ", $resposta->json('mensagem'));
        $this->assertSame($foto, $this->fotografia());
        // o controle: a cria, que não tem fato dela, corrige o próprio sexo
        $this->corrigir($cria->id, ['sexo' => 'femea'], 'corrige-cria')->assertSuccessful();
    }

    public function test_o_sexo_nao_se_corrige_com_a_marca_de_touro_nem_a_de_rufiao(): void
    {
        // LC2.28: o desenho cita só a "marca de futuro touro"; a do rufião também é só de macho (guarda do `Animal`),
        // então é a mesma recusa com frase, não um erro 500.
        $futuroTouro = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'funcao_reprodutiva' => 'touro']);
        $rufiao = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'funcao_reprodutiva' => 'rufiao']);
        $semMarca = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem']);
        $foto = $this->fotografia();

        foreach ([$futuroTouro, $rufiao] as $animal) {
            $resposta = $this->corrigir($animal->id, ['sexo' => 'femea'], "corrige-marca-{$animal->id}");
            $resposta->assertStatus(422);
            $this->assertStringStartsWith('O sexo não se corrige: ', $resposta->json('mensagem'));
            $this->assertStringContainsString("nº {$animal->id}", $resposta->json('mensagem'));
        }
        $this->assertSame($foto, $this->fotografia());
        $this->corrigir($semMarca->id, ['sexo' => 'femea'], 'corrige-sem-marca')->assertSuccessful(); // o controle
    }

    public function test_a_raca_e_a_mae_se_corrigem_mesmo_com_prenhez_e_cio(): void
    {
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $mae = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        app(ConfirmacaoPrenhezService::class)->registrar($this->usuarioId, $this->fazenda, $vaca->id, 'positivo', 'toque', $this->dia(5).' 09:00:00', 'prenhez-2');

        $this->corrigir($vaca->id, ['raca' => 'Girolando', 'mae_id' => $mae->id], 'corrige-sem-sexo')->assertSuccessful();

        $this->assertSame('Girolando', DB::table('animais')->where('id', $vaca->id)->value('raca'));
        $this->assertSame($mae->id, (int) DB::table('animais')->where('id', $vaca->id)->value('mae_id'));
    }

    // ---- o que a correção não toca e quem pode ----------------------------------------------------

    public function test_a_categoria_a_finalidade_e_o_custo_nao_se_corrigem_aqui(): void
    {
        $animal = $this->animal(['finalidade' => 'corte']);
        $foto = $this->fotografia();

        foreach (['categoria' => 'adulto', 'finalidade' => 'leite', 'custo_aquisicao' => 1.0, 'status' => 'vendido', 'nome' => 'Faísca', 'lote_id' => 1] as $campo => $valor) {
            // LC2.27: campo que a correção não conhece é recusado (422), não ignorado em silêncio
            $this->corrigir($animal->id, [$campo => $valor], "corrige-{$campo}")->assertStatus(422);
        }

        $this->assertSame($foto, $this->fotografia());
    }

    public function test_a_correcao_nao_segura_o_desfazer_da_compra(): void
    {
        // DE5: o nome, a identificação e a correção de cadastro não seguram um desfazer
        $c = $this->comprarGarrotes();
        $this->corrigir($c['animais'][0], ['raca' => 'Girolando', 'identificacao' => '1001'], 'corrige-na-compra')->assertSuccessful();

        $this->desfazerCompra($c['compra'], 'desfaz-depois-da-correcao')->assertStatus(201);

        $this->assertSame('desfeito', DB::table('animais')->where('id', $c['animais'][0])->value('status'));
    }

    public function test_o_animal_que_nao_esta_no_rebanho_nao_se_corrige(): void
    {
        $vendido = $this->animal(['status' => 'vendido', 'data_saida' => $this->dia(2)]);
        $desfeito = $this->animal(['status' => 'desfeito', 'data_saida' => $this->dia(2)]);
        $foto = $this->fotografia();

        $this->corrigir($vendido->id, ['raca' => 'Gir'], 'corrige-vendido')->assertStatus(422);
        $this->corrigir($desfeito->id, ['raca' => 'Gir'], 'corrige-desfeito')->assertStatus(422);

        $this->assertSame($foto, $this->fotografia());
        $this->corrigir($this->animal()->id, ['raca' => 'Gir'], 'corrige-ativo')->assertSuccessful(); // o controle
    }

    public function test_animal_de_outra_fazenda_e_o_que_nao_existe_dao_a_mesma_resposta_sem_efeito(): void
    {
        $vizinha = $this->outraFazenda();
        $deOutra = $this->animal(['raca' => 'Gir'], $vizinha);
        $foto = $this->fotografia();

        $doOutro = $this->corrigir($deOutra->id, ['raca' => 'Girolando'], 'corrige-de-outra');
        $inexistente = $this->corrigir(987654, ['raca' => 'Girolando'], 'corrige-inexistente');
        $naFazendaErrada = $this->corrigir($this->animal()->id, ['raca' => 'Girolando'], 'corrige-fazenda-errada', $vizinha);

        $doOutro->assertStatus(422);
        $inexistente->assertStatus(422);
        $naFazendaErrada->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $doOutro->json('mensagem'));
        $this->assertSame($inexistente->json('mensagem'), $naFazendaErrada->json('mensagem'));
        $this->assertSame('Gir', DB::table('animais')->where('id', $deOutra->id)->value('raca'));
        $this->assertSame($foto['cadastro'], DB::table('animal_cadastro_historico')->count());
    }

    public function test_so_dono_e_gerente_corrigem_e_quem_nao_opera_a_fazenda_nao(): void
    {
        $animal = $this->animal();
        $estranha = $this->umaSegundaPessoa('carla@fora.com', []);
        $gerente = $this->umaSegundaPessoa('diego@gerente.com', [$this->fazenda => 'gerente']);
        $foto = $this->fotografia();

        $this->comoPessoa($estranha)->postJson("/api/animais/{$animal->id}/corrigir-cadastro", ['fazenda_id' => $this->fazenda, 'raca' => 'Gir', 'chave_idempotencia' => 'estranha'])->assertStatus(422);
        $this->assertSame($foto, $this->fotografia());

        $this->comoPessoa($gerente)->postJson("/api/animais/{$animal->id}/corrigir-cadastro", ['fazenda_id' => $this->fazenda, 'raca' => 'Gir', 'chave_idempotencia' => 'gerente'])->assertSuccessful();
        $this->assertSame('Gir', DB::table('animais')->where('id', $animal->id)->value('raca'));
    }

    // ---- apoio ----------------------------------------------------------------------------------------

    private function vacinarPeloServico(Animal $animal): void
    {
        $insumo = (int) DB::table('insumos')->where('fazenda_id', $this->fazenda)->value('id');
        app(EventoSaudeService::class)->registrar($this->usuarioId, $this->fazenda, [$animal->id], $insumo, 1, 'Vacina contra aftosa', $this->dia(3).' 10:00:00', 'vacina-garrote');
    }
}
