<?php

namespace Tests\Feature\VerticalRebanho;

use App\Models\Animal;
use App\Models\Piquete;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * E4-A2.10 (LC2.3): as rotas do pacote 2 (nascimentos, desmamas, mortes, volta, reclassificações e a configuração da desmama)
 * respondem 201 e, no reenvio da mesma chave, 200; recusam campo desconhecido com 422; pedem o dia ("Informe a data."); e a ficha
 * do animal ganha os itens `desmama`, `categoria`, `finalidade`, `troca` e `transferencia` (com `data` e `por`), menos o fato desfeito.
 * Valores diferentes em tudo (R3); os dias saem do "hoje da fazenda".
 */
class RotasDoRebanhoTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function enviar(string $metodo, string $caminho, array $corpo): TestResponse
    {
        return $this->auth()->json($metodo, $caminho, ['fazenda_id' => $this->fazenda] + $corpo);
    }

    // ---- as rotas, o reenvio e o campo desconhecido ----------------------------------------------

    public function test_o_nascimento_um_a_um_e_o_desfazer_pelas_rotas_com_o_reenvio_e_o_campo_desconhecido(): void
    {
        $mae = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']);
        $corpo = ['modo' => 'um_a_um', 'data' => $this->dia(2), 'chave_idempotencia' => 'nasc-1', 'filhotes' => [['mae_id' => $mae->id, 'sexo' => 'macho', 'peso_nascimento' => 31.4]]];

        $primeira = $this->enviar('POST', '/api/nascimentos', $corpo)->assertStatus(201);
        $primeira->assertJsonPath('reenvio_detectado', false);
        $this->assertSame(1, DB::table('animais')->where('mae_id', $mae->id)->count());
        $this->enviar('POST', '/api/nascimentos', $corpo)->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, DB::table('animais')->where('mae_id', $mae->id)->count(), 'o reenvio não cria outro animal');

        // campo que a rota não conhece: 422, sem efeito (também dentro do filhote e os campos do outro modo)
        $this->enviar('POST', '/api/nascimentos', ['chave_idempotencia' => 'nasc-2', 'banana' => 1] + $corpo)->assertStatus(422);
        $this->enviar('POST', '/api/nascimentos', ['chave_idempotencia' => 'nasc-3', 'filhotes' => [['sexo' => 'macho', 'cor' => 'preta']]] + $corpo)->assertStatus(422);
        $this->enviar('POST', '/api/nascimentos', ['chave_idempotencia' => 'nasc-4', 'machos' => 2] + $corpo)->assertStatus(422);
        $this->assertSame(1, DB::table('nascimentos')->count());

        $id = (int) $primeira->json('nascimento.id');
        $this->enviar('POST', "/api/nascimentos/{$id}/desfazer", ['chave_idempotencia' => 'desf-1', 'extra' => 1])->assertStatus(422);
        $this->enviar('POST', "/api/nascimentos/{$id}/desfazer", ['chave_idempotencia' => 'desf-1', 'motivo' => 'foi engano'])->assertStatus(201);
        $this->enviar('POST', "/api/nascimentos/{$id}/desfazer", ['chave_idempotencia' => 'desf-1'])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
    }

    public function test_o_nascimento_varios_pela_rota_e_o_dia_e_obrigatorio(): void
    {
        $piquete = $this->piquete();
        $this->enviar('POST', '/api/nascimentos', ['modo' => 'varios', 'machos' => 2, 'femeas' => 1, 'raca' => 'Nelore', 'piquete_id' => $piquete, 'data' => $this->dia(1), 'chave_idempotencia' => 'nasc-v'])
            ->assertStatus(201);
        $this->assertSame(3, DB::table('animais')->where('piquete_id', $piquete)->count());

        $this->enviar('POST', '/api/nascimentos', ['modo' => 'varios', 'machos' => 1, 'chave_idempotencia' => 'nasc-sem-dia'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Informe a data.');
        $this->enviar('POST', '/api/nascimentos', ['machos' => 1, 'data' => $this->dia(1), 'chave_idempotencia' => 'nasc-sem-modo'])->assertStatus(422);
        $this->assertSame(1, DB::table('nascimentos')->count());
    }

    public function test_a_desmama_o_usar_valor_a_configuracao_e_o_desfazer(): void
    {
        $nascido = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda']);
        $this->enviar('PUT', '/api/configuracoes/desmama', ['valor_macho' => 1580.5, 'valor_femea' => 1490.25, 'chave_idempotencia' => 'cfg-1'])->assertOk();
        $this->enviar('PUT', '/api/configuracoes/desmama', ['valor_macho' => 1.5, 'chave_idempotencia' => 'cfg-2', 'cor' => 1])->assertStatus(422);
        $this->assertSame('1580.50', number_format((float) DB::table('configuracoes_fazenda')->where('fazenda_id', $this->fazenda)->value('valor_desmama_macho'), 2, '.', ''));

        $corpo = ['confirma_desmama_cedo' => true, 'animal_ids' => [$nascido->id], 'data' => $this->dia(1), 'chave_idempotencia' => 'desm-1'];
        $desmama = $this->enviar('POST', '/api/desmamas', $corpo)->assertStatus(201);
        $this->enviar('POST', '/api/desmamas', $corpo)->assertStatus(200);
        $this->enviar('POST', '/api/desmamas', ['chave_idempotencia' => 'desm-x', 'extra' => 1] + $corpo)->assertStatus(422);
        $this->assertSame('jovem', DB::table('animais')->where('id', $nascido->id)->value('categoria'));

        // o "usar valor" não leva `data`, e recusa quem leva
        $pendente = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda']);
        $this->enviar('POST', '/api/desmamas/usar-valor', ['animal_ids' => [$pendente->id], 'data' => $this->dia(1), 'chave_idempotencia' => 'uv-0'])->assertStatus(422);
        $this->enviar('POST', '/api/desmamas/usar-valor', ['animal_ids' => [$pendente->id], 'chave_idempotencia' => 'uv-1'])->assertStatus(201);
        $this->assertSame('1490.25', number_format((float) DB::table('animais')->where('id', $pendente->id)->value('custo_aquisicao'), 2, '.', ''));

        $this->enviar('POST', '/api/desmamas/'.$desmama->json('desmama.id').'/desfazer', ['chave_idempotencia' => 'desm-desf'])->assertStatus(201);
        $this->assertSame('bezerro', DB::table('animais')->where('id', $nascido->id)->value('categoria'));
    }

    public function test_a_morte_o_sumico_a_volta_e_o_desfazer_da_morte(): void
    {
        $morrer = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $sumir = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $morte = $this->enviar('POST', '/api/mortes', ['tipo' => 'morte', 'causa' => 'outra', 'causa_outra' => 'Trovão', 'animal_ids' => [$morrer->id], 'data' => $this->dia(3), 'chave_idempotencia' => 'm-1'])->assertStatus(201);
        $this->assertSame('Trovão', DB::table('mortes')->where('id', $morte->json('morte.id'))->value('causa'));
        $this->enviar('POST', '/api/mortes', ['tipo' => 'sumico', 'causa' => 'roubado', 'animal_ids' => [$sumir->id], 'data' => $this->dia(3), 'chave_idempotencia' => 'm-2'])->assertStatus(201);
        $this->enviar('POST', '/api/mortes', ['tipo' => 'banana', 'causa' => 'doença', 'animal_ids' => [$sumir->id], 'data' => $this->dia(3), 'chave_idempotencia' => 'm-3'])->assertStatus(422);
        $this->enviar('POST', '/api/mortes', ['tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$sumir->id], 'chave_idempotencia' => 'm-4'])->assertStatus(422)->assertJsonPath('mensagem', 'Informe a data.');
        $this->enviar('POST', '/api/mortes', ['tipo' => 'morte', 'causa' => 'doença', 'animal_ids' => [$sumir->id], 'data' => $this->dia(1), 'chave_idempotencia' => 'm-5', 'x' => 1])->assertStatus(422);

        $this->enviar('POST', "/api/animais/{$sumir->id}/volta", ['data' => $this->dia(1), 'chave_idempotencia' => 'v-1', 'x' => 1])->assertStatus(422);
        $this->enviar('POST', "/api/animais/{$sumir->id}/volta", ['chave_idempotencia' => 'v-1'])->assertStatus(422)->assertJsonPath('mensagem', 'Informe a data.');
        $this->enviar('POST', "/api/animais/{$sumir->id}/volta", ['data' => $this->dia(1), 'chave_idempotencia' => 'v-1'])->assertStatus(201);
        $this->enviar('POST', "/api/animais/{$sumir->id}/volta", ['data' => $this->dia(1), 'chave_idempotencia' => 'v-1'])->assertStatus(200);
        $this->assertSame('ativo', DB::table('animais')->where('id', $sumir->id)->value('status'));

        $this->enviar('POST', '/api/mortes/'.$morte->json('morte.id').'/desfazer', ['chave_idempotencia' => 'm-desf'])->assertStatus(201);
        $this->assertSame('ativo', DB::table('animais')->where('id', $morrer->id)->value('status'));
    }

    public function test_as_reclassificacoes_e_os_desfazeres(): void
    {
        $a = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem']);
        $categoria = $this->enviar('POST', '/api/reclassificacoes/categoria', ['categoria' => 'adulto', 'animal_ids' => [$a->id], 'data' => $this->dia(2), 'chave_idempotencia' => 'rc-1'])->assertStatus(201);
        $finalidade = $this->enviar('POST', '/api/reclassificacoes/finalidade', ['finalidade' => 'corte', 'animal_ids' => [$a->id], 'data' => $this->dia(2), 'chave_idempotencia' => 'rf-1'])->assertStatus(201);
        $this->enviar('POST', '/api/reclassificacoes/categoria', ['categoria' => 'jovem', 'animal_ids' => [$a->id], 'chave_idempotencia' => 'rc-2'])->assertStatus(422)->assertJsonPath('mensagem', 'Informe a data.');
        $this->enviar('POST', '/api/reclassificacoes/finalidade', ['categoria' => 'corte', 'animal_ids' => [$a->id], 'data' => $this->dia(2), 'chave_idempotencia' => 'rf-2'])->assertStatus(422);

        // o desfazer de um registro que não existe é recusado, sem efeito
        $this->enviar('POST', '/api/reclassificacoes/finalidade/987654/desfazer', ['chave_idempotencia' => 'cruzado'])->assertStatus(422);
        $this->assertSame('adulto', DB::table('animais')->where('id', $a->id)->value('categoria'));
        $this->enviar('POST', '/api/reclassificacoes/categoria/'.$categoria->json('reclassificacao.id').'/desfazer', ['chave_idempotencia' => 'rc-desf'])->assertStatus(201);
        $this->enviar('POST', '/api/reclassificacoes/finalidade/'.$finalidade->json('reclassificacao.id').'/desfazer', ['chave_idempotencia' => 'rf-desf'])->assertStatus(201);
        $this->assertSame('jovem', DB::table('animais')->where('id', $a->id)->value('categoria'));
    }

    // ---- a ficha: os itens novos -----------------------------------------------------------------

    public function test_a_ficha_traz_a_desmama_a_categoria_a_finalidade_a_troca_e_a_transferencia_e_tira_o_desfeito(): void
    {
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda']);
        $this->enviar('PUT', '/api/configuracoes/desmama', ['valor_macho' => 1710.75, 'chave_idempotencia' => 'cfg'])->assertOk();
        $desmama = $this->enviar('POST', '/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => [$bezerro->id], 'data' => $this->dia(6), 'chave_idempotencia' => 'f-desm'])->assertStatus(201);
        $this->enviar('POST', '/api/reclassificacoes/categoria', ['categoria' => 'adulto', 'animal_ids' => [$bezerro->id], 'data' => $this->dia(5), 'chave_idempotencia' => 'f-cat'])->assertStatus(201);
        $desfeita = $this->enviar('POST', '/api/reclassificacoes/finalidade', ['finalidade' => 'cria', 'animal_ids' => [$bezerro->id], 'data' => $this->dia(4), 'chave_idempotencia' => 'f-fin'])->assertStatus(201);

        $historico = $this->historicoDe($bezerro->id);
        $porTipo = collect($historico)->groupBy('tipo');
        $this->assertSame(['Bruno Costa'], $porTipo['desmama']->pluck('por')->all());
        $this->assertSame($this->dia(6), $porTipo['desmama'][0]['data']);
        $this->assertSame(['bezerro', 0.0, false], [$porTipo['desmama'][0]['antes']['categoria'], (float) $porTipo['desmama'][0]['antes']['custo'], $porTipo['desmama'][0]['antes']['estimado']]);
        $this->assertSame(['jovem', 1710.75, true], [$porTipo['desmama'][0]['depois']['categoria'], (float) $porTipo['desmama'][0]['depois']['custo'], $porTipo['desmama'][0]['depois']['estimado']]);
        $this->assertSame([['jovem', 'adulto', 'Bruno Costa', $this->dia(5)]], $porTipo['categoria']->map(fn ($i) => [$i['de'], $i['para'], $i['por'], $i['data']])->all());
        $this->assertSame([null, 'cria', 'Bruno Costa', $this->dia(4)], [$porTipo['finalidade'][0]['de'], $porTipo['finalidade'][0]['para'], $porTipo['finalidade'][0]['por'], $porTipo['finalidade'][0]['data']]);

        // DC1: o fato desfeito fica no histórico, com o dia do desfazer e quem desfez; o que vale vem com `desfeita` nulo
        $this->assertNull($porTipo['finalidade'][0]['desfeita']);
        $this->enviar('POST', '/api/reclassificacoes/finalidade/'.$desfeita->json('reclassificacao.id').'/desfazer', ['chave_idempotencia' => 'f-fin-d'])->assertStatus(201);
        $fin = collect($this->historicoDe($bezerro->id))->firstWhere('tipo', 'finalidade');
        $this->assertSame([$this->dia(0), 'Bruno Costa'], [$fin['desfeita']['em'], $fin['desfeita']['por']]);
        $this->enviar('POST', '/api/desmamas/'.$desmama->json('desmama.id').'/desfazer', ['chave_idempotencia' => 'f-desm-d'])->assertStatus(422); // a categoria mudou depois: segura
        $this->assertArrayHasKey('desmama', collect($this->historicoDe($bezerro->id))->groupBy('tipo')->all());
    }

    /** DC1: a desmama e a mudança de categoria desfeitas ficam na ficha, com o dia e quem desfez; o que vale vem com `desfeita` nulo. */
    public function test_a_desmama_e_a_categoria_desfeitas_ficam_na_ficha_com_o_dia_e_quem_desfez(): void
    {
        $bezerro = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda']);
        $this->enviar('PUT', '/api/configuracoes/desmama', ['valor_femea' => 1633.5, 'chave_idempotencia' => 'cfg-dc1'])->assertOk();
        $desmama = $this->enviar('POST', '/api/desmamas', ['confirma_desmama_cedo' => true, 'animal_ids' => [$bezerro->id], 'data' => $this->dia(3), 'chave_idempotencia' => 'dc1-desm'])->assertStatus(201);
        $this->assertNull(collect($this->historicoDe($bezerro->id))->firstWhere('tipo', 'desmama')['desfeita']);

        $this->enviar('POST', '/api/desmamas/'.$desmama->json('desmama.id').'/desfazer', ['chave_idempotencia' => 'dc1-desm-d'])->assertStatus(201);
        $item = collect($this->historicoDe($bezerro->id))->firstWhere('tipo', 'desmama');
        $this->assertSame([$this->dia(3), $this->dia(0), 'Bruno Costa'], [$item['data'], $item['desfeita']['em'], $item['desfeita']['por']]);

        $jovem = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem']);
        $categoria = $this->enviar('POST', '/api/reclassificacoes/categoria', ['categoria' => 'adulto', 'animal_ids' => [$jovem->id], 'data' => $this->dia(2), 'chave_idempotencia' => 'dc1-cat'])->assertStatus(201);
        $this->enviar('POST', '/api/reclassificacoes/categoria/'.$categoria->json('reclassificacao.id').'/desfazer', ['chave_idempotencia' => 'dc1-cat-d'])->assertStatus(201);
        $cat = collect($this->historicoDe($jovem->id))->firstWhere('tipo', 'categoria');
        $this->assertSame([$this->dia(2), 'Bruno Costa'], [$cat['data'], $cat['desfeita']['por']]);
        $this->assertSame($this->dia(0), $cat['desfeita']['em']);
    }

    /** DC2: a lista vai do mais novo ao mais antigo, pelo dia de entrada e, no empate, pelo maior id; o destino da transferência entra com a `data_entrada`. */
    public function test_a_lista_de_animais_vai_do_mais_novo_ao_mais_antigo_pela_entrada(): void
    {
        $velho = $this->animal(['data_entrada' => $this->dia(30)]);
        $novo = $this->animal(['data_entrada' => $this->dia(1)]);
        $meio = $this->animal(['data_entrada' => $this->dia(10)]);
        $empateA = $this->animal(['data_entrada' => $this->dia(5)]);
        $empateB = $this->animal(['data_entrada' => $this->dia(5)]);

        $ids = fn () => collect($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk()->json('animais'))->pluck('id')->all();
        $this->assertSame([$novo->id, $empateB->id, $empateA->id, $meio->id, $velho->id], $ids());

        $destino = $this->outraFazendaDoTitular();
        $this->enviar('POST', '/api/transferencias', ['fazenda_destino_id' => $destino, 'animal_ids' => [$velho->id], 'data' => $this->dia(0), 'chave_idempotencia' => 'dc2-tr'])->assertStatus(201);
        $noDestino = (int) DB::table('transferencia_animal')->where('animal_origem_id', $velho->id)->value('animal_destino_id');
        $this->assertSame($this->dia(0), substr((string) DB::table('animais')->where('id', $noDestino)->value('data_entrada'), 0, 10));
        $lista = $this->auth()->getJson("/api/animais?fazenda_id={$destino}")->assertOk()->json('animais');
        $this->assertSame($noDestino, $lista[0]['id']);
    }

    public function test_a_ficha_traz_a_troca_nos_dois_lados_e_a_transferencia_e_o_animal_da_troca_tem_a_origem_troca(): void
    {
        $sai = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $troca = $this->enviar('POST', '/api/trocas', [
            'contraparte' => 'Fazenda Santa Rita', 'data' => $this->dia(3), 'animal_ids' => [$sai->id], 'valor_combinado' => 5230.40,
            'grupos' => [['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir']], 'chave_idempotencia' => 't-1',
        ])->assertStatus(201);
        $entrou = (int) $troca->json('troca.entram.0.animal_id');

        $saiu = collect($this->historicoDe($sai->id))->firstWhere('tipo', 'troca');
        $this->assertSame(['saiu', 'Fazenda Santa Rita', 'Bruno Costa', $this->dia(3)], [$saiu['sentido'], $saiu['contraparte'], $saiu['por'], $saiu['data']]);
        $chegou = collect($this->historicoDe($entrou))->firstWhere('tipo', 'troca');
        $this->assertSame(['entrou', $troca->json('troca.id')], [$chegou['sentido'], $chegou['troca_id']]);
        $this->assertSame('troca', DB::table('animais')->where('id', $entrou)->value('tipo_origem'));

        // a transferência: o `saiu` na origem, o `chegou` no destino, os dois com o nome da outra fazenda
        $destino = $this->outraFazendaDoTitular();
        $vai = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem']);
        $this->enviar('POST', '/api/transferencias', ['fazenda_destino_id' => $destino, 'animal_ids' => [$vai->id], 'data' => $this->dia(2), 'chave_idempotencia' => 'tr-1'])->assertStatus(201);
        $naOrigem = collect($this->historicoDe($vai->id))->firstWhere('tipo', 'transferencia');
        $this->assertSame(['saiu', 'Fazenda Santa Luzia', 'Bruno Costa', $this->dia(2)], [$naOrigem['sentido'], $naOrigem['outra_fazenda'], $naOrigem['por'], $naOrigem['data']]);
        $noDestino = (int) DB::table('transferencia_animal')->where('animal_origem_id', $vai->id)->value('animal_destino_id');
        $chegada = collect($this->auth()->getJson("/api/animais/{$noDestino}?fazenda_id={$destino}")->assertOk()->json('historico'))->firstWhere('tipo', 'transferencia');
        $this->assertSame(['chegou', 'Fazenda Boa Vista'], [$chegada['sentido'], $chegada['outra_fazenda']]);

        // DC3: desfeita a transferência, o item fica nos dois lados, riscado, com `desfeita: {em, por}`
        $id = (int) DB::table('transferencias_fazenda')->value('id');
        $this->enviar('POST', "/api/transferencias/{$id}/desfazer", ['chave_idempotencia' => 'tr-d'])->assertStatus(201);
        $naOrigem = collect($this->historicoDe($vai->id))->firstWhere('tipo', 'transferencia');
        $this->assertSame(['saiu', 'Bruno Costa'], [$naOrigem['sentido'], $naOrigem['desfeita']['por']]);
        $this->assertSame($this->dia(0), $naOrigem['desfeita']['em']);
        $ficha = $this->auth()->getJson("/api/animais/{$noDestino}?fazenda_id={$destino}")->assertOk();
        $chegada = collect($ficha->json('historico'))->firstWhere('tipo', 'transferencia');
        $this->assertSame(['chegou', 'Bruno Costa', $this->dia(0)], [$chegada['sentido'], $chegada['desfeita']['por'], $chegada['desfeita']['em']]);
        $this->assertNull($ficha->json('animal.veio_da'), 'o desfeito não vira origem');

        // DC3: a troca desfeita fica nos dois lados, riscada
        $this->enviar('POST', '/api/trocas/'.$troca->json('troca.id').'/desfazer', ['chave_idempotencia' => 't-d'])->assertStatus(201);
        $saiu = collect($this->historicoDe($sai->id))->firstWhere('tipo', 'troca');
        $chegou = collect($this->historicoDe($entrou))->firstWhere('tipo', 'troca');
        $this->assertSame(['saiu', 'Bruno Costa', $this->dia(0)], [$saiu['sentido'], $saiu['desfeita']['por'], $saiu['desfeita']['em']]);
        $this->assertSame(['entrou', 'Bruno Costa'], [$chegou['sentido'], $chegou['desfeita']['por']]);
    }

    public function test_o_animal_que_entrou_pela_troca_aparece_na_venda_com_a_origem_troca_e_a_contraparte(): void
    {
        $sai = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $troca = $this->enviar('POST', '/api/trocas', [
            'contraparte' => 'Fazenda Santa Rita', 'data' => $this->dia(4), 'animal_ids' => [$sai->id], 'valor_combinado' => 4120.30,
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Gir']], 'chave_idempotencia' => 't-o',
        ])->assertStatus(201);
        $entrou = (int) $troca->json('troca.entram.0.animal_id');
        $venda = $this->enviar('POST', '/api/vendas', ['animal_ids' => [$entrou], 'valor_bruto' => 5000.00, 'data_venda' => $this->dia(1).' 10:00:00', 'chave_idempotencia' => 'v-troca']);
        $venda->assertStatus(201);

        $detalhe = $this->auth()->getJson('/api/vendas/'.$venda->json('venda.id').'?fazenda_id='.$this->fazenda)->assertOk();
        $origem = $detalhe->json('venda.animais.0.origem') ?? $detalhe->json('animais.0.origem');
        $this->assertSame(['troca', $this->dia(4), 'Fazenda Santa Rita'], [$origem['tipo'], $origem['data'], $origem['contraparte']]);
    }

    private function piquete(): int
    {
        return (int) Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete do nascimento'])->id;
    }
}
