<?php

namespace Tests\Feature\VerticalTransferenciaFazenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Services\MarcacaoCioService;
use App\Services\PesagemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // o registro no histórico do lote (LACUNA: o texto do tipo; aqui, o que se lê é o animal e quem)
        $lote = $this->auth()->getJson("/api/lotes/{$lugar['lote']}?fazenda_id={$this->fazenda}")->assertOk();
        $registro = $lote->json('lote.historico.0') ?? $lote->json('historico.0');
        $this->assertNotNull($registro, 'o lote ganha uma linha de histórico');
        $this->assertEqualsCanonicalizing([$a, $b], $registro['animal_ids']);
        $this->assertSame('Bruno Costa', $registro['usuario']);
        $this->assertNotSame('colocados', $registro['tipo']);
    }

    // ---- o número novo e o "Veio da…" --------------------------------------------------------

    public function test_a_ficha_do_destino_diz_de_onde_veio(): void
    {
        $c = $this->comprarNovilhas();
        $dia = $this->dia(3);
        $this->transferir([$c['animais'][2]], null, $dia)->assertStatus(201);
        $destinoId = $this->noDestino($c['animais'][2]);

        // LACUNA: o formato do "Veio da…" não está no desenho; a leitura mais provável é `animal.veio_da`
        // com a fazenda, o dia e o número de antes. A frase vai pronta na tela (site).
        $ficha = $this->auth()->getJson("/api/animais/{$destinoId}?fazenda_id={$this->destino}")->assertOk();
        $ficha->assertJsonPath('animal.status', 'ativo');
        $ficha->assertJsonPath('animal.veio_da.fazenda', 'Fazenda Boa Esperança');
        $ficha->assertJsonPath('animal.veio_da.data', $dia);
        $ficha->assertJsonPath('animal.veio_da.animal_id', $c['animais'][2]);
        $ficha->assertJsonPath('animal.veio_da.categoria', 'jovem');
        $ficha->assertJsonPath('animal.veio_da.sexo', 'femea');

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
        $this->assertNotContains('compra_desfeita', $tipos);
        $this->assertNotContains('venda_anulada', $tipos);
        foreach ($historico as $item) {
            if (in_array($item['tipo'], ['saude', 'cio'], true)) {
                // LACUNA: a marca "na Fazenda Boa Esperança" vem em `fazenda` (o nome da fazenda de antes)
                $this->assertSame('Fazenda Boa Esperança', $item['fazenda'] ?? null, "o {$item['tipo']} de antes vem marcado");
            }
        }
        $this->assertNotNull($evento);
        $this->assertNotNull($cio);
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
