<?php

namespace Tests\Feature\VerticalTransferenciaFazenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\MarcacaoCioService;
use App\Services\PesagemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalTransferenciaFazenda\Concerns\PreparaTransferencia;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB5, DE8, desenho 8, INV-051 e INV-052 novas): a transferência entre fazendas do mesmo
 * titular pela tela. O dia é o escolhido; vai junto a categoria, a finalidade, o sexo, a raça, o nome, a
 * identificação, o custo e a mãe (quando ela está no destino ou vai junto); o animal de lote sai do lote com o
 * registro e chega sem lote; o animal ganha outro número no destino e a ficha diz de onde veio; o histórico de
 * antes aparece marcado, sem as contas e as vendas; a recusa não deixa efeito. Os testes são escritos antes do
 * código (E4-A2.03): hoje falham porque a rota `POST /api/transferencias` não existe e o serviço grava o dia do
 * clique e perde o que vai junto. Valores diferentes em tudo (R3); os dias saem de `HojeDaFazenda`.
 */
class TransferenciaPelaTelaTest extends TestCase
{
    use PreparaTransferencia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAsDuasFazendas();
    }

    // ---- o dia escolhido e o que vai junto ----------------------------------------------------

    public function test_transfere_no_dia_escolhido_e_leva_o_que_vai_junto(): void
    {
        $c = $this->comprarNovilhas();
        [$a, $b, $d] = $c['animais'];
        DB::table('animais')->where('id', $a)->update(['finalidade' => 'corte', 'nome' => 'Mimosa', 'identificacao' => '2041']);
        DB::table('animais')->where('id', $b)->update(['finalidade' => 'leite', 'nome' => 'Estrela', 'identificacao' => '2042']);
        DB::table('animais')->where('id', $d)->update(['finalidade' => 'corte', 'nome' => null, 'identificacao' => null]);
        $dia = $this->dia(2);
        $antes = Animal::count();

        $resposta = $this->transferir($c['animais'], null, $dia, 'transf-junto');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $this->assertSame($antes + 3, Animal::count(), 'três animais novos no destino, nenhum a mais');
        $transferencia = DB::table('transferencias_fazenda')->sole();
        $this->assertSame($dia, substr((string) $transferencia->data, 0, 10), 'o dia escolhido, na coluna nova de dia (DE8)');
        $this->assertSame($this->fazenda, (int) $transferencia->fazenda_origem_id);
        $this->assertSame($this->destino, (int) $transferencia->fazenda_destino_id);

        $esperado = [
            $a => ['custo' => '1810.40', 'raca' => 'Nelore', 'finalidade' => 'corte', 'nome' => 'Mimosa', 'identificacao' => '2041'],
            $b => ['custo' => '2275.15', 'raca' => 'Gir', 'finalidade' => 'leite', 'nome' => 'Estrela', 'identificacao' => '2042'],
            $d => ['custo' => '2490.90', 'raca' => 'Girolando', 'finalidade' => 'corte', 'nome' => null, 'identificacao' => null],
        ];
        foreach ($esperado as $origemId => $e) {
            $origem = DB::table('animais')->where('id', $origemId)->first();
            $this->assertSame('transferido', $origem->status);
            $this->assertSame($dia, substr((string) $origem->data_saida, 0, 10), 'saiu no dia escolhido');

            $destinoId = $this->noDestino($origemId);
            $this->assertNotSame($origemId, $destinoId, 'o animal ganha outro número no destino');
            $novo = DB::table('animais')->where('id', $destinoId)->first();
            $this->assertSame($this->destino, (int) $novo->fazenda_id);
            $this->assertSame('ativo', $novo->status);
            $this->assertSame($dia, substr((string) $novo->data_entrada, 0, 10), 'chegou no dia escolhido');
            $this->assertNull($novo->data_saida);
            $this->assertSame($e['custo'], number_format((float) $novo->custo_aquisicao, 2, '.', ''), 'o custo vai junto');
            $this->assertSame('femea', $novo->sexo);
            $this->assertSame('jovem', $novo->categoria, 'a categoria vai junto');
            $this->assertSame($e['finalidade'], $novo->finalidade, 'a finalidade vai junto');
            $this->assertSame($e['raca'], $novo->raca);
            $this->assertSame($e['nome'], $novo->nome);
            $this->assertSame($e['identificacao'], $novo->identificacao, 'a identificação vai junto');
            $this->assertNull($novo->lote_id);
            $this->assertNull($novo->piquete_id, 'o piquete é da outra fazenda e não vai');
        }
        $this->assertSame(0, Animal::where('fazenda_id', $this->fazenda)->where('status', 'ativo')->count());
        $this->assertSame(3, Animal::where('fazenda_id', $this->destino)->where('status', 'ativo')->count());
    }

    public function test_a_mae_que_vai_junto_continua_mae_no_destino(): void
    {
        $mae = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']);
        $cria = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'bezerro', 'mae_id' => $mae->id]);

        $this->transferir([$mae->id, $cria->id])->assertStatus(201);

        $this->assertSame($this->noDestino($mae->id), (int) DB::table('animais')->where('id', $this->noDestino($cria->id))->value('mae_id'));
        $this->assertNull(DB::table('animais')->where('id', $this->noDestino($mae->id))->value('mae_id'));
    }

    public function test_a_mae_que_ja_esta_no_destino_continua_mae_da_cria_que_chega_depois(): void
    {
        $mae = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']);
        $cria = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'bezerro', 'mae_id' => $mae->id]);
        $this->transferir([$mae->id], null, $this->dia(4), 'transf-mae')->assertStatus(201);

        $this->transferir([$cria->id], null, $this->dia(2), 'transf-cria')->assertStatus(201);

        $this->assertSame($this->noDestino($mae->id), (int) DB::table('animais')->where('id', $this->noDestino($cria->id))->value('mae_id'));
    }

    public function test_controle_a_mae_que_fica_na_origem_nao_vai_para_a_cria(): void
    {
        $mae = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']);
        $cria = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'bezerro', 'mae_id' => $mae->id]);

        $this->transferir([$cria->id])->assertStatus(201);

        $this->assertNull(DB::table('animais')->where('id', $this->noDestino($cria->id))->value('mae_id'), 'a mãe da outra fazenda não vira mãe no destino');
        $this->assertSame('ativo', DB::table('animais')->where('id', $mae->id)->value('status'), 'a mãe segue na origem');
        $this->assertSame($mae->id, (int) DB::table('animais')->where('id', $cria->id)->value('mae_id'), 'a linha da origem não muda além da saída');
    }

    // ---- o animal de lote (INV-051 nova) ----------------------------------------------------

    public function test_o_animal_de_lote_sai_do_lote_com_o_registro_e_chega_sem_lote(): void
    {
        $c = $this->comprarNovilhas();
        $lugar = $this->porNoLoteENoPiquete($c['animais'], 'Novilhas de reposição', 'Açude');
        [$a, $b, $ficam] = $c['animais'];
        $this->assertSame(3, DB::table('animais')->where('lote_id', $lugar['lote'])->where('status', 'ativo')->count());

        $this->transferir([$a, $b])->assertStatus(201);

        foreach ([$a, $b] as $id) {
            $this->assertNull(DB::table('animais')->where('id', $id)->value('lote_id'), 'sai do lote na origem');
            $this->assertNull(DB::table('animais')->where('id', $this->noDestino($id))->value('lote_id'), 'chega sem lote');
        }
        $this->assertSame($lugar['lote'], (int) DB::table('animais')->where('id', $ficam)->value('lote_id'), 'o que ficou continua no lote');
        $this->assertSame(1, DB::table('animais')->where('lote_id', $lugar['lote'])->where('status', 'ativo')->count());

        // LC2.23: o animal guarda o piquete (como na venda) e a linha da transferência guarda o lote de antes
        foreach ([$a, $b] as $id) {
            $this->assertSame($lugar['piquete'], (int) DB::table('animais')->where('id', $id)->value('piquete_id'), 'a origem guarda o piquete');
            $this->assertSame($lugar['lote'], (int) DB::table('transferencia_animal')->where('animal_origem_id', $id)->value('lote_id'), 'o lote de antes fica na linha');
        }
        $this->assertNull(DB::table('transferencia_animal')->where('animal_origem_id', $ficam)->value('lote_id'), 'o que não foi não tem linha com lote');

        // o registro no histórico do lote (LC2.2: `lote_historico.tipo` `transferidos`; aqui, o que se lê é o animal e quem)
        $lote = $this->auth()->getJson("/api/lotes/{$lugar['lote']}?fazenda_id={$this->fazenda}")->assertOk();
        $registro = $lote->json('lote.historico.0') ?? $lote->json('historico.0');
        $this->assertNotNull($registro, 'o lote ganha uma linha de histórico');
        $this->assertEqualsCanonicalizing([$a, $b], $registro['animal_ids']);
        $this->assertSame('Bruno Costa', $registro['usuario']);
        $this->assertSame('transferidos', $registro['tipo']);
    }

    // ---- o número novo e o "Veio da…" --------------------------------------------------------

    public function test_a_ficha_do_destino_diz_de_onde_veio(): void
    {
        $c = $this->comprarNovilhas();
        $dia = $this->dia(3);
        $this->transferir([$c['animais'][2]], null, $dia)->assertStatus(201);
        $destinoId = $this->noDestino($c['animais'][2]);

        // LC2.24: `animal.veio_da` é `{fazenda, data, animal_id, categoria, sexo, frase}`; a frase (RB5) vai pronta.
        $ficha = $this->auth()->getJson("/api/animais/{$destinoId}?fazenda_id={$this->destino}")->assertOk();
        $ficha->assertJsonPath('animal.status', 'ativo');
        $ficha->assertJsonPath('animal.veio_da.fazenda', 'Fazenda Boa Esperança');
        $ficha->assertJsonPath('animal.veio_da.data', $dia);
        $ficha->assertJsonPath('animal.veio_da.animal_id', $c['animais'][2]);
        $ficha->assertJsonPath('animal.veio_da.categoria', 'jovem');
        $ficha->assertJsonPath('animal.veio_da.sexo', 'femea');
        $this->assertNotEmpty($ficha->json('animal.veio_da.frase'));

        // o controle: o animal que nunca foi transferido não tem "Veio da…"
        $outro = $this->auth()->getJson("/api/animais/{$c['animais'][0]}?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertNull($outro->json('animal.veio_da'));
    }

    public function test_o_historico_de_antes_aparece_marcado_e_as_contas_e_as_vendas_nao_vao(): void
    {
        $c = $this->comprarNovilhas();
        $vaca = $c['animais'][1];
        $this->comprarVacina();
        $evento = $this->vacinar([$vaca], $this->dia(5), 'vacina-origem');
        $touro = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 9100, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'reprodutor', 'data_entrada' => $this->dia(10)])->id;
        $cio = app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->fazenda, $vaca, $touro, $this->dia(4), 'cio-origem')['marcacao'];
        $contas = $this->contas();
        $eventosAntes = ['origem' => $this->eventos($this->fazenda), 'destino' => $this->eventos($this->destino)];

        $this->transferir([$vaca])->assertStatus(201);

        $this->assertSame($contas, $this->contas(), 'a transferência não cria compra, venda, obrigação, parcela nem lançamento');
        $this->assertGreaterThan($eventosAntes['origem'], $this->eventos($this->fazenda), 'um evento na fazenda de origem');
        $this->assertGreaterThan($eventosAntes['destino'], $this->eventos($this->destino), 'um evento na fazenda de destino');

        $destinoId = $this->noDestino($vaca);
        $historico = $this->auth()->getJson("/api/animais/{$destinoId}?fazenda_id={$this->destino}")->assertOk()->json('historico');
        $tipos = array_column($historico, 'tipo');
        $this->assertContains('saude', $tipos);
        $this->assertContains('cio', $tipos);
        // o item da própria fazenda (a chegada no destino) traz `fazenda` nulo
        foreach ($historico as $item) {
            if (! in_array($item['tipo'], ['saude', 'cio'], true) && array_key_exists('fazenda', $item)) {
                $this->assertNull($item['fazenda'], "o {$item['tipo']} do destino não leva a marca de outra fazenda");
            }
        }
        $this->assertNotContains('compra_desfeita', $tipos);
        $this->assertNotContains('venda_anulada', $tipos);
        foreach ($historico as $item) {
            if (in_array($item['tipo'], ['saude', 'cio'], true)) {
                // LC2.24: a marca "na Fazenda Boa Esperança" vem em `fazenda` (o nome da fazenda de antes)
                $this->assertSame('Fazenda Boa Esperança', $item['fazenda'] ?? null, "o {$item['tipo']} de antes vem marcado");
            }
        }
        $this->assertNotNull($evento);
        $this->assertNotNull($cio);
    }

    /** LC2.40 (QR3, A): a marca de rufião e a de futuro touro vão junto; o sem marca chega sem marca; o desfazer não mexe na origem. */
    public function test_a_marca_de_rufiao_e_a_de_futuro_touro_vao_na_transferencia_e_o_desfazer_nao_muda_a_origem(): void
    {
        $rufiao = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'adulto', 'funcao_reprodutiva' => 'rufiao'])->id;
        $futuroTouro = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'jovem', 'funcao_reprodutiva' => 'touro'])->id;
        $semMarca = $this->animalNaOrigem(['sexo' => 'macho', 'categoria' => 'adulto'])->id;

        $resposta = $this->transferir([$rufiao, $futuroTouro, $semMarca], null, null, 'transf-marca');

        $resposta->assertStatus(201);
        $this->assertSame('rufiao', DB::table('animais')->where('id', $this->noDestino($rufiao))->value('funcao_reprodutiva'));
        $this->assertSame('touro', DB::table('animais')->where('id', $this->noDestino($futuroTouro))->value('funcao_reprodutiva'));
        $this->assertNull(DB::table('animais')->where('id', $this->noDestino($semMarca))->value('funcao_reprodutiva'), 'o controle: sem marca na origem, sem marca no destino');

        // o desfazer: a origem nunca perdeu a marca, e os do destino saem do rebanho
        $transferencia = (int) DB::table('transferencias_fazenda')->value('id');
        $this->desfazerTransferencia($transferencia)->assertStatus(201);
        $this->assertSame('rufiao', DB::table('animais')->where('id', $rufiao)->value('funcao_reprodutiva'));
        $this->assertSame('touro', DB::table('animais')->where('id', $futuroTouro)->value('funcao_reprodutiva'));
        $this->assertSame('ativo', DB::table('animais')->where('id', $rufiao)->value('status'));

        // o rufião que chegou marcado entra em "Quem montou" no destino, e a ficha dele mostra o cio que montou
        $this->transferir([$rufiao], null, null, 'transf-marca-2')->assertStatus(201);
        $rufiaoNoDestino = $this->noDestino($rufiao);
        $vacaNoDestino = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'adulto'], $this->destino)->id;
        app(MarcacaoCioService::class)->registrar($this->usuarioId, $this->destino, $vacaNoDestino, $rufiaoNoDestino, $this->dia(1), 'cio-destino');
        $historico = $this->auth()->getJson("/api/animais/{$rufiaoNoDestino}?fazenda_id={$this->destino}")->assertOk()->json('historico');
        $this->assertContains('montou', array_column($historico, 'tipo'));
    }

    // ---- a segunda vez, o reenvio e a volta por outra transferência ---------------------------

    public function test_a_segunda_transferencia_do_mesmo_animal_e_recusada_sem_efeito(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir([$c['animais'][0]], null, $this->dia(3), 'transf-1')->assertStatus(201);
        $antes = $this->retrato();

        $resposta = $this->transferir([$c['animais'][0]], null, $this->dia(2), 'transf-2');

        $resposta->assertStatus(422);
        $this->assertSame($antes, $this->retrato(), 'a linha transferida não se transfere de novo');
    }

    public function test_o_reenvio_com_a_mesma_chave_devolve_a_mesma_transferencia(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir($c['animais'], null, $this->dia(2), 'transf-reenvio')->assertStatus(201);
        $antes = $this->retrato();

        $segunda = $this->transferir($c['animais'], null, $this->dia(2), 'transf-reenvio');

        $segunda->assertSuccessful();
        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame(1, DB::table('transferencias_fazenda')->count());
    }

    public function test_o_animal_do_destino_pode_voltar_por_outra_transferencia_com_outro_numero(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir([$c['animais'][1]], null, $this->dia(4), 'ida')->assertStatus(201);
        $noDestino = $this->noDestino($c['animais'][1]);

        $this->transferir([$noDestino], $this->fazenda, $this->dia(2), 'volta', $this->destino)->assertStatus(201);

        $deVolta = $this->noDestino($noDestino);
        $this->assertNotContains($deVolta, [$c['animais'][1], $noDestino], 'a volta é outro animal, com outro número');
        $this->assertSame('ativo', DB::table('animais')->where('id', $deVolta)->value('status'));
        $this->assertSame($this->fazenda, (int) DB::table('animais')->where('id', $deVolta)->value('fazenda_id'));
        $this->assertSame('transferido', DB::table('animais')->where('id', $c['animais'][1])->value('status'), 'a linha antiga segue fechada (INV-052)');
        $this->assertSame('2275.15', number_format((float) DB::table('animais')->where('id', $deVolta)->value('custo_aquisicao'), 2, '.', ''), 'o custo atravessa as duas idas');
    }

    // ---- o fuso: o dia não passa do hoje de nenhuma das duas fazendas (LC2.22, DAr13) -----------

    public function test_o_dia_nao_pode_passar_do_hoje_do_destino_a_oeste_perto_da_meia_noite(): void
    {
        // 03:30 UTC de 08/12: Goiás (Brasília) já está em 08/12; o Acre (UTC-5) ainda está em 07/12.
        $this->travelTo(Carbon::parse('2026-12-08 03:30:00', 'UTC'));
        DB::table('fazendas')->where('id', $this->fazenda)->update(['estado' => 'GO', 'fuso' => 'America/Sao_Paulo']);
        DB::table('fazendas')->where('id', $this->destino)->update(['estado' => 'AC', 'fuso' => 'America/Rio_Branco']);
        $c = $this->comprarNovilhas();
        $this->assertSame('2026-12-08', $this->dia(0), 'o hoje da origem');
        $this->assertSame('2026-12-07', $this->dia(0, $this->destino), 'o hoje do destino');
        $antes = $this->retrato();

        // 08/12 é hoje na origem, mas é amanhã no destino: a frase está na FR1; só a recusa e a falta de efeito
        $this->transferir($c['animais'], null, '2026-12-08', 'transf-fuso-depois')->assertStatus(422);
        $this->assertSame($antes, $this->retrato(), 'a recusa não deixa efeito');
        $this->assertSame(0, DB::table('transferencias_fazenda')->count());

        // controle: 07/12, o hoje do destino, passa, e vira a saída da origem e a entrada do destino
        $this->transferir($c['animais'], null, '2026-12-07', 'transf-fuso-ok')->assertStatus(201);
        $this->assertSame('2026-12-07', substr((string) DB::table('transferencias_fazenda')->value('data'), 0, 10));
        $this->assertSame('2026-12-07', substr((string) DB::table('animais')->where('id', $this->noDestino($c['animais'][0]))->value('data_entrada'), 0, 10));
        $this->assertSame('2026-12-07', substr((string) DB::table('animais')->where('id', $c['animais'][0])->value('data_saida'), 0, 10));
    }

    public function test_o_dia_de_origem_a_oeste_vale_o_hoje_dela_e_o_destino_a_leste_nao_barra(): void
    {
        // origem no Acre (07/12), destino em Goiás (08/12): o limite é o hoje da origem, 07/12
        $this->travelTo(Carbon::parse('2026-12-08 03:30:00', 'UTC'));
        DB::table('fazendas')->where('id', $this->fazenda)->update(['estado' => 'AC', 'fuso' => 'America/Rio_Branco']);
        DB::table('fazendas')->where('id', $this->destino)->update(['estado' => 'GO', 'fuso' => 'America/Sao_Paulo']);
        $c = $this->comprarNovilhas();
        $antes = $this->retrato();

        $this->transferir($c['animais'], null, '2026-12-08', 'transf-oeste-depois')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->assertSame($antes, $this->retrato());

        $this->transferir($c['animais'], null, '2026-12-07', 'transf-oeste-ok')->assertStatus(201);
    }

    // ---- o brinco no destino (RB6, LC2.6) -----------------------------------------------------

    public function test_a_transferencia_recusa_o_animal_cuja_identificacao_ja_e_de_um_ativo_do_destino(): void
    {
        $c = $this->comprarNovilhas();
        [$a, $b] = $c['animais'];
        DB::table('animais')->where('id', $a)->update(['identificacao' => '3310']);
        DB::table('animais')->where('id', $b)->update(['identificacao' => '3311']);
        $dono = $this->animalNaOrigem([], $this->destino);
        DB::table('animais')->where('id', $dono->id)->update(['identificacao' => '3310']); // o brinco do destino é o mesmo do `$a`
        $antes = $this->retrato();

        // a frase está na FR1: só a recusa; o pedido cai inteiro, o `$b` livre também não vai
        $this->transferir([$a, $b], null, null, 'transf-brinco')->assertStatus(422);
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', DB::table('animais')->where('id', $a)->value('status'));
        $this->assertSame('3310', DB::table('animais')->where('id', $a)->value('identificacao'), 'o brinco não se apaga');

        // controles: o brinco diferente passa; e o brinco igual ao de um animal que já saiu do destino também
        $this->transferir([$b], null, null, 'transf-brinco-livre')->assertStatus(201);
        DB::table('animais')->where('id', $dono->id)->update(['status' => 'vendido', 'data_saida' => $this->dia(1, $this->destino)]);
        $this->transferir([$a], null, null, 'transf-brinco-liberado')->assertStatus(201);
        $this->assertSame('3310', DB::table('animais')->where('id', $this->noDestino($a))->value('identificacao'));
    }

    // ---- as recusas: só o mesmo titular e quem opera as duas -----------------------------------

    public function test_recusa_a_fazenda_de_outro_titular_mesmo_para_o_dono_das_duas(): void
    {
        $c = $this->comprarNovilhas();
        $outroTitular = Titular::create(['documento' => '11144477735', 'tipo_documento' => 'cpf']);
        $deFora = Fazenda::create(['nome' => 'Fazenda Outro Titular', 'titular_id' => $outroTitular->id])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $deFora, 'papel' => 'dono']);
        $antes = $this->retrato();

        $this->transferir($c['animais'], $deFora)->assertStatus(422);

        $this->assertSame($antes, $this->retrato());
        $this->transferir($c['animais'])->assertStatus(201); // o controle: a do mesmo titular passa
    }

    public function test_recusa_a_fazenda_do_mesmo_titular_em_que_a_pessoa_nao_opera(): void
    {
        $c = $this->comprarNovilhas();
        $terceira = Fazenda::create(['nome' => 'Fazenda Terceira', 'titular_id' => $this->titularId])->id;
        $antes = $this->retrato();

        $this->transferir($c['animais'], $terceira)->assertStatus(422);

        $this->assertSame($antes, $this->retrato());
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $terceira, 'papel' => 'gerente']);
        $this->transferir($c['animais'], $terceira, null, 'transf-gerente')->assertStatus(201); // o controle: o gerente opera
    }

    public function test_animal_de_outra_fazenda_e_o_que_nao_existe_dao_a_mesma_recusa_sem_efeito(): void
    {
        $c = $this->comprarNovilhas();
        $vizinha = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $dela = Animal::create(['fazenda_id' => $vizinha, 'custo_aquisicao' => 3333, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'jovem'])->id;
        $antes = $this->retrato();

        $deOutra = $this->transferir([$c['animais'][0], $dela]);
        $inexistente = $this->transferir([$c['animais'][0], 987654], null, null, 'transf-inexistente');

        $deOutra->assertStatus(422);
        $inexistente->assertStatus(422);
        $this->assertSame($inexistente->json('mensagem'), $deOutra->json('mensagem'), 'a mesma resposta para o que é de outra fazenda e para o que não existe');
        $this->assertSame($antes, $this->retrato(), 'tudo ou nada: nem o animal bom saiu');
        $this->assertSame('ativo', DB::table('animais')->where('id', $dela)->value('status'));
    }

    public function test_quem_nao_opera_nenhuma_das_duas_nao_transfere_nem_le_a_ficha_do_destino(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir([$c['animais'][0]])->assertStatus(201);
        $destinoId = $this->noDestino($c['animais'][0]);
        $estranha = $this->umaSegundaPessoa('carla@outra.com', []);
        $antes = $this->retrato();

        $this->comoPessoa($estranha)->postJson('/api/transferencias', [
            'fazenda_id' => $this->fazenda, 'fazenda_destino_id' => $this->destino, 'animal_ids' => [$c['animais'][1]],
            'data' => $this->dia(2), 'chave_idempotencia' => 'estranha-1',
        ])->assertStatus(422);
        $daFicha = $this->comoPessoa($estranha)->getJson("/api/animais/{$destinoId}?fazenda_id={$this->destino}");
        $inexistente = $this->comoPessoa($estranha)->getJson('/api/animais/987654?fazenda_id='.$this->destino);

        $this->assertSame($inexistente->status(), $daFicha->status());
        $this->assertSame($inexistente->json('mensagem'), $daFicha->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_quem_opera_so_o_destino_le_o_animal_dele_e_nao_o_da_origem(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir([$c['animais'][0]])->assertStatus(201);
        $destinoId = $this->noDestino($c['animais'][0]);
        $gerenteDoDestino = $this->umaSegundaPessoa('carla@destino.com', [$this->destino => 'gerente']);

        $this->comoPessoa($gerenteDoDestino)->getJson("/api/animais/{$destinoId}?fazenda_id={$this->destino}")->assertOk();
        $daOrigem = $this->comoPessoa($gerenteDoDestino)->getJson("/api/animais/{$c['animais'][1]}?fazenda_id={$this->destino}");
        $inexistente = $this->comoPessoa($gerenteDoDestino)->getJson('/api/animais/987654?fazenda_id='.$this->destino);

        $this->assertSame($inexistente->status(), $daOrigem->status(), 'o animal da origem pelo destino não existe para ele');
        $this->assertSame($inexistente->json('mensagem'), $daOrigem->json('mensagem'));
        $this->comoPessoa($gerenteDoDestino)->getJson("/api/animais/{$c['animais'][1]}?fazenda_id={$this->fazenda}")->assertStatus(422);
    }

    // ---- as datas (DE8, INV-072) ----------------------------------------------------------------

    public function test_a_data_depois_de_hoje_e_recusada_e_a_de_hoje_passa(): void
    {
        $c = $this->comprarNovilhas();
        $antes = $this->retrato();

        $depois = $this->transferir($c['animais'], null, $this->dia(-1), 'transf-amanha');

        $depois->assertStatus(422);
        $depois->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->assertSame($antes, $this->retrato());
        $this->transferir($c['animais'], null, $this->dia(0), 'transf-hoje')->assertStatus(201);
        $this->assertSame($this->dia(0), substr((string) DB::table('transferencias_fazenda')->value('data'), 0, 10));
    }

    public function test_a_data_antes_da_chegada_na_origem_e_recusada_com_a_frase_da_fd2(): void
    {
        $c = $this->comprarNovilhas();
        $nova = $c['animais'][0];
        $antes = $this->retrato();

        $resposta = $this->transferir([$nova], null, $this->dia(11), 'transf-antes');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "A novilha nº {$nova} chegou à fazenda em {$this->br($this->dia(10))}. A data não pode ser antes disso.");
        $this->assertSame($antes, $this->retrato());
        $this->transferir([$nova], null, $this->dia(10), 'transf-no-dia')->assertStatus(201); // o controle: no dia da chegada passa
    }

    public function test_a_data_antes_de_um_fato_ja_lancado_e_recusada_e_no_dia_do_fato_passa(): void
    {
        $c = $this->comprarNovilhas();
        $nova = $c['animais'][1];
        app(PesagemService::class)->registrar($this->usuarioId, $this->fazenda, $nova, 318.5, $this->dia(4), 'pesagem-origem');
        $antes = $this->retrato();

        $resposta = $this->transferir([$nova], null, $this->dia(5), 'transf-antes-do-fato');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', "A novilha nº {$nova} foi pesada em {$this->br($this->dia(4))}. A data não pode ser antes disso.");
        $this->assertSame($antes, $this->retrato());
        $this->transferir([$nova], null, $this->dia(4), 'transf-no-dia-do-fato')->assertStatus(201);
    }

    public function test_a_chegada_no_destino_e_o_dia_escolhido_e_nao_o_dia_do_clique(): void
    {
        $c = $this->comprarNovilhas();
        $this->transferir([$c['animais'][2]], null, $this->dia(6), 'transf-seis-dias')->assertStatus(201);
        $destinoId = $this->noDestino($c['animais'][2]);

        // a chegada no destino vale como o dia da entrada: um fato lá, antes dela, é recusado (INV-072)
        $this->comprarVacina('compra-vacina-destino');
        $antes = $this->retrato();
        $recusada = app(PesagemService::class);
        try {
            $recusada->registrar($this->usuarioId, $this->destino, $destinoId, 301.2, $this->dia(7), 'pesagem-antes-da-chegada');
            $this->fail('esperava a recusa da FD2');
        } catch (\DomainException $e) {
            $this->assertSame("A novilha nº {$destinoId} chegou à fazenda em {$this->br($this->dia(6))}. A data não pode ser antes disso.", $e->getMessage());
        }
        $this->assertSame($antes, $this->retrato());
        $recusada->registrar($this->usuarioId, $this->destino, $destinoId, 301.2, $this->dia(6), 'pesagem-no-dia-da-chegada');
        $this->assertSame(1, DB::table('pesagens')->where('animal_id', $destinoId)->count());
    }

    // ---- apoio ---------------------------------------------------------------------------------

    /** As contas e as vendas que a transferência não pode mexer, contadas. @return array<string, int> */
    private function contas(): array
    {
        $contas = [];
        foreach (['compras', 'vendas', 'obrigacoes_financeiras', 'formas_pagamento', 'lancamentos', 'lancamentos_fiscais'] as $tabela) {
            $contas[$tabela] = DB::table($tabela)->count();
        }

        return $contas;
    }

    private function eventos(int $fazenda): int
    {
        return DB::table('eventos_dominio')->where('fazenda_id', $fazenda)->count();
    }
}
