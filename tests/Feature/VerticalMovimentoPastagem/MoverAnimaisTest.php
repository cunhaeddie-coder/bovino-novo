<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Models\Lote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAp7 (PG04): mover o lote inteiro, uma parte, animais escolhidos e o lote
 * dividido entre piquetes. O sistema escolhe os animais do menor número para
 * o maior (PAS8) e grava quais foram, com a origem de cada um.
 */
class MoverAnimaisTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    public function test_mover_o_lote_inteiro_grava_o_movimento_o_destino_e_uma_linha_por_animal(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes do Açude');
        [, $deOutroLote] = $this->loteCom(2, 'Matrizes');
        $acude = $this->piquete('Açude', 30);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-04')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $movimento = (int) $r->json('movimento.id');
        $linha = DB::table('movimentos_pastagem')->where('id', $movimento)->first();
        $this->assertSame($this->fazenda, (int) $linha->fazenda_id);
        $this->assertSame($this->dono, (int) $linha->usuario_id);
        $this->assertSame('2026-12-04', $this->dia($linha->data));
        $this->assertSame($lote, (int) $linha->lote_id);
        $this->assertNull($linha->desfeito_em);
        $this->assertSame(1, DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimento)->count());
        $this->assertSame([$ids[0] => null, $ids[1] => null, $ids[2] => null], $this->origensDo($movimento));
        foreach ($ids as $id) {
            $this->assertSame($acude, $this->piqueteDe($id));
        }
        foreach ($deOutroLote as $id) {
            $this->assertNull($this->piqueteDe($id), 'quem é de outro lote não se mexe');
        }
        $this->assertSame(1, $this->eventos('animais_movidos'));
    }

    public function test_a_origem_de_cada_linha_e_o_lugar_de_antes_do_animal(): void
    {
        [$lote, $ids] = $this->loteCom(6, 'Novilhas');
        $pasto = $this->piquete('Pasto Velho', 20);
        $grota = $this->piquete('Grota', 45);
        $cerrado = $this->piquete('Cerrado', 25);
        $this->noPiquete([$ids[0], $ids[1]], $pasto);
        $this->noPiquete([$ids[2], $ids[3], $ids[4]], $grota);

        $movimento = $this->moverLoteEm($lote, $cerrado, '2026-12-05');

        $this->assertSame([
            $ids[0] => $pasto, $ids[1] => $pasto,
            $ids[2] => $grota, $ids[3] => $grota, $ids[4] => $grota,
            $ids[5] => null,
        ], $this->origensDo($movimento));
        foreach ($ids as $id) {
            $this->assertSame($cerrado, $this->piqueteDe($id));
        }
    }

    public function test_lote_dividido_move_so_os_que_estao_no_piquete_escolhido(): void
    {
        [$lote, $ids] = $this->loteCom(5, 'Garrotes divididos');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 40);
        $brejo = $this->piquete('Brejo', 35);
        $this->noPiquete([$ids[0], $ids[1], $ids[2]], $acude);
        $this->noPiquete([$ids[3], $ids[4]], $grota);

        $movimento = $this->moverLoteEm($lote, $brejo, '2026-12-05', $acude);

        $this->assertSame([$ids[0] => $acude, $ids[1] => $acude, $ids[2] => $acude], $this->origensDo($movimento));
        $this->assertSame($brejo, $this->piqueteDe($ids[0]));
        $this->assertSame($grota, $this->piqueteDe($ids[3]), 'os da Grota ficam onde estão');
        $this->assertSame($grota, $this->piqueteDe($ids[4]));
    }

    public function test_do_lote_so_os_sem_piquete(): void
    {
        [$lote, $ids] = $this->loteCom(5, 'Novilhas soltas');
        $acude = $this->piquete('Açude', 30);
        $cerrado = $this->piquete('Cerrado', 25);
        $this->noPiquete([$ids[0], $ids[1]], $acude);

        $r = $this->mover($this->selecaoLote($lote, null, true), [['piquete_id' => $cerrado]])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame([$ids[2] => null, $ids[3] => null, $ids[4] => null], $this->origensDo($movimento));
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertSame($cerrado, $this->piqueteDe($ids[4]));
    }

    public function test_so_uma_parte_do_lote_por_quantidade_leva_os_menores_numeros(): void
    {
        [$lote, $ids] = $this->loteCom(6, 'Garrotes em parte');
        $baixada = $this->piquete('Baixada', 30);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $baixada, 'quantidade' => 2]])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame([$ids[0], $ids[1]], $this->animaisLevadosPara($movimento, $baixada));
        $this->assertSame($baixada, $this->piqueteDe($ids[0]));
        $this->assertSame($baixada, $this->piqueteDe($ids[1]));
        $this->assertNull($this->piqueteDe($ids[2]), 'o resto do lote fica onde estava');
        $this->assertNull($this->piqueteDe($ids[5]));
    }

    public function test_so_uma_parte_por_quantidade_e_categoria_escolhe_dentro_da_categoria(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote misturado'])->id;
        $adultos = $this->animais(3, ['lote_id' => $lote, 'categoria' => 'adulto']);
        $jovens = $this->animais(4, ['lote_id' => $lote, 'categoria' => 'jovem']);
        $retiro = $this->piquete('Retiro', 28);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $retiro, 'quantidade' => 3, 'categoria' => 'jovem']])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame([$jovens[0], $jovens[1], $jovens[2]], $this->animaisLevadosPara($movimento, $retiro));
        foreach ($adultos as $id) {
            $this->assertNull($this->piqueteDe($id), 'os adultos têm números menores, mas não são da categoria pedida');
        }
        $this->assertNull($this->piqueteDe($jovens[3]));
    }

    public function test_animais_soltos_com_lugares_diferentes_vao_para_o_destino(): void
    {
        [$a, $b, $c] = $this->animais(3, ['categoria' => 'jovem']);
        $outro = $this->animal();
        $pasto = $this->piquete('Pasto Novo', 18);
        $retiro = $this->piquete('Retiro', 33);
        $this->noPiquete([$b], $pasto);

        $r = $this->mover($this->selecaoAnimais([$c, $a, $b]), [['piquete_id' => $retiro]])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('lote_id'));
        $this->assertSame([$a => null, $b => $pasto, $c => null], $this->origensDo($movimento));
        $this->assertSame($retiro, $this->piqueteDe($b));
        $this->assertNull($this->piqueteDe($outro));
    }

    public function test_animais_escolhidos_de_um_lote_nao_mexem_nos_outros_do_lote(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes escolhidos');
        $grota = $this->piquete('Grota', 21);

        $movimento = $this->moverAnimaisEm([$ids[1], $ids[3]], $grota, '2026-12-05');

        $this->assertSame([$ids[1] => null, $ids[3] => null], $this->origensDo($movimento));
        $this->assertSame($grota, $this->piqueteDe($ids[1]));
        $this->assertNull($this->piqueteDe($ids[0]));
        $this->assertNull($this->piqueteDe($ids[2]));
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $ids[1])->value('lote_id'), 'mover não tira do lote');
    }

    public function test_dividir_o_lote_em_dois_destinos_o_ultimo_leva_o_resto(): void
    {
        [$lote, $ids] = $this->loteCom(7, 'Garrotes divididos em dois');
        $acude = $this->piquete('Açude', 30);
        $cerrado = $this->piquete('Cerrado', 26);

        $r = $this->mover($this->selecaoLote($lote), [
            ['piquete_id' => $acude, 'quantidade' => 4],
            ['piquete_id' => $cerrado],
        ])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame(2, DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimento)->count());
        $this->assertSame(array_slice($ids, 0, 4), $this->animaisLevadosPara($movimento, $acude));
        $this->assertSame(array_slice($ids, 4), $this->animaisLevadosPara($movimento, $cerrado));
        $this->assertSame($acude, $this->piqueteDe($ids[3]));
        $this->assertSame($cerrado, $this->piqueteDe($ids[4]));
        $this->assertSame(1, DB::table('movimentos_pastagem')->count(), 'a divisão é um movimento só');
        $this->assertSame(1, $this->eventos('animais_movidos'));
    }

    public function test_dividir_com_categoria_no_primeiro_destino_e_o_resto_no_ultimo(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote misturado'])->id;
        $bezerros = $this->animais(2, ['lote_id' => $lote, 'categoria' => 'bezerro']);
        $jovens = $this->animais(3, ['lote_id' => $lote, 'categoria' => 'jovem']);
        $mangueira = $this->piquete('Mangueira', 15);
        $sede = $this->piquete('Sede', 50);

        $r = $this->mover($this->selecaoLote($lote), [
            ['piquete_id' => $mangueira, 'quantidade' => 2, 'categoria' => 'jovem'],
            ['piquete_id' => $sede],
        ])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame([$jovens[0], $jovens[1]], $this->animaisLevadosPara($movimento, $mangueira));
        $this->assertSame([$bezerros[0], $bezerros[1], $jovens[2]], $this->animaisLevadosPara($movimento, $sede));
    }

    public function test_juntar_de_novo_move_so_os_que_ainda_nao_estao_no_destino(): void
    {
        [$lote, $ids] = $this->loteCom(9, 'Garrotes a juntar');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 40);
        $this->noPiquete(array_slice($ids, 0, 5), $acude);
        $this->noPiquete(array_slice($ids, 5), $grota);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame(array_slice($ids, 5), $this->animaisLevadosPara($movimento, $acude), 'os 5 que já estavam não ganham linha');
        $this->assertSame(4, DB::table('movimento_pastagem_animais')->where('movimento_id', $movimento)->count());
        $this->assertSame('ja_ocupado', $this->destinoDo($movimento, $acude)->descanso);
        $this->assertSame([$ids[5] => $grota, $ids[6] => $grota, $ids[7] => $grota, $ids[8] => $grota], $this->origensDo($movimento));
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertSame($acude, $this->piqueteDe($ids[8]));
        $this->assertSame(4, $r->json('movimento.quantidade'));
        $this->assertSame(1, $this->eventos('animais_movidos'));
    }

    public function test_destino_sem_ninguem_para_entrar_nao_ganha_linha_de_destino(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Novilhas');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 40);
        $this->noPiquete([$ids[0], $ids[1]], $acude);

        // O Açude pega os dois menores, que já estão lá; o resto vai para a Grota.
        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 2], ['piquete_id' => $grota]])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame(1, DB::table('movimento_pastagem_destinos')->where('movimento_id', $movimento)->count());
        $this->assertNull($this->destinoDo($movimento, $acude));
        $this->assertSame([$ids[2], $ids[3]], $this->animaisLevadosPara($movimento, $grota));
        $this->assertSame([$grota], array_map(fn ($d) => (int) $d['piquete_id'], $r->json('movimento.destinos')));
    }

    public function test_dois_destinos_com_quantidade_deixam_o_resto_onde_estava(): void
    {
        [$lote, $ids] = $this->loteCom(8, 'Garrotes em duas partes');
        $acude = $this->piquete('Açude', 30);
        $cerrado = $this->piquete('Cerrado', 26);

        $r = $this->mover($this->selecaoLote($lote), [
            ['piquete_id' => $acude, 'quantidade' => 3],
            ['piquete_id' => $cerrado, 'quantidade' => 2],
        ])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame(array_slice($ids, 0, 3), $this->animaisLevadosPara($movimento, $acude));
        $this->assertSame(array_slice($ids, 3, 2), $this->animaisLevadosPara($movimento, $cerrado));
        foreach (array_slice($ids, 5) as $id) {
            $this->assertNull($this->piqueteDe($id), 'o resto fica onde estava');
        }
        $this->assertSame(5, DB::table('movimento_pastagem_animais')->where('movimento_id', $movimento)->count());
        $this->assertSame(5, $r->json('movimento.quantidade'));
    }

    public function test_a_resposta_traz_o_movimento_lido_do_lote_dividido(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote lido'])->id;
        $garrotes = $this->animais(3, ['lote_id' => $lote, 'categoria' => 'jovem', 'sexo' => 'macho']);
        $novilhas = $this->animais(2, ['lote_id' => $lote, 'categoria' => 'jovem', 'sexo' => 'femea']);
        $pasto = $this->piquete('Pasto Velho', 20);
        $acude = $this->piquete('Açude', 36);
        $grota = $this->piquete('Grota', 44);
        $this->noPiquete([$garrotes[0], $garrotes[1]], $pasto);

        $r = $this->mover($this->selecaoLote($lote), [
            ['piquete_id' => $acude, 'quantidade' => 3],
            ['piquete_id' => $grota],
        ], '2026-12-04')->assertCreated();

        $m = $r->json('movimento');
        $this->assertSame($lote, (int) $m['lote']['id']);
        $this->assertSame('Lote lido', $m['lote']['nome']);
        $this->assertSame('Dono Fazenda Boa Esperança', $m['usuario']);
        $this->assertNull($m['carga']);
        $this->assertSame(5, $m['quantidade']);
        $this->assertSame('2026-12-04', $this->dia($m['data']));
        $this->assertSame([], $m['reabertos']);
        $this->assertNull($m['desfeito']);
        $this->assertTrue($m['pode_desfazer']);
        $this->assertNull($m['motivo_nao_desfaz']);

        $destinos = collect($m['destinos'])->keyBy('piquete_id');
        $this->assertSame(['Açude', 3, 'primeira_entrada', null, 36], [
            $destinos[$acude]['nome'], $destinos[$acude]['quantidade'], $destinos[$acude]['descanso'],
            $destinos[$acude]['dias_vazio'], $destinos[$acude]['prazo_descanso'],
        ]);
        $this->assertSame(['Grota', 2, 44], [$destinos[$grota]['nome'], $destinos[$grota]['quantidade'], $destinos[$grota]['prazo_descanso']]);

        // Origens: 2 vieram do Pasto Velho e 3 estavam sem piquete (piquete_id e nome nulos).
        $origens = collect($m['origens']);
        $this->assertSame(2, $origens->firstWhere('piquete_id', $pasto)['quantidade']);
        $semPiquete = $origens->first(fn ($o) => $o['piquete_id'] === null);
        $this->assertNull($semPiquete['nome']);
        $this->assertSame(3, $semPiquete['quantidade']);

        // Grupos: "os 3 garrotes e as 2 novilhas" (sexo e categoria, com a quantidade).
        $grupos = collect($m['grupos'])->mapWithKeys(fn ($g) => [$g['sexo'].'/'.$g['categoria'] => $g['quantidade']])->all();
        $this->assertSame(['macho/jovem' => 3, 'femea/jovem' => 2], $grupos);
    }

    public function test_na_selecao_de_animais_o_movimento_lido_tem_lote_nulo(): void
    {
        $ids = $this->animais(2, ['categoria' => 'adulto', 'sexo' => 'femea']);
        $retiro = $this->piquete('Retiro', 28);

        $r = $this->mover($this->selecaoAnimais($ids), [['piquete_id' => $retiro]])->assertCreated();

        $this->assertNull($r->json('movimento.lote'));
        $this->assertSame(2, $r->json('movimento.quantidade'));
    }

    public function test_a_lista_traz_os_desfeitos_e_vem_por_data_e_id_decrescentes(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes da lista');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $cerrado = $this->piquete('Cerrado', 30);
        $primeiro = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $terceiro = $this->moverAnimaisEm([$ids[0]], $cerrado, '2026-12-02');
        $this->desfazer($terceiro, 'desfaz-terceiro')->assertOk();
        $segundo = $this->moverLoteEm($lote, $grota, '2026-12-04');

        $r = $this->como($this->token)->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([$segundo, $terceiro, $primeiro], array_map(fn ($m) => (int) $m['id'], $r->json('movimentos')));
        $desfeito = $r->json('movimentos.1');
        $this->assertNotNull($desfeito['desfeito']);
        $this->assertSame('Dono Fazenda Boa Esperança', $desfeito['desfeito']['usuario']);
        $this->assertFalse($desfeito['pode_desfazer']);
        $this->assertNull($desfeito['motivo_nao_desfaz'], 'o já desfeito não tem motivo');
        $this->assertNull($r->json('movimentos.2.desfeito'));
    }

    public function test_mover_numa_data_passada_grava_essa_data(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes de ontem');
        $piquete = $this->piquete('Brejo', 30);

        $movimento = $this->moverLoteEm($lote, $piquete, '2026-11-28');

        $this->assertSame('2026-11-28', $this->dia(DB::table('movimentos_pastagem')->where('id', $movimento)->value('data')));
    }

    public function test_listar_o_historico_filtra_por_piquete_e_por_animal(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes do histórico');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $primeiro = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $segundo = $this->moverAnimaisEm([$ids[0]], $grota, '2026-12-03');

        $doGrota = $this->como($this->token)->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}&piquete_id={$grota}")->assertOk();
        $this->assertSame([$segundo], array_map(fn ($m) => (int) $m['id'], $doGrota->json('movimentos')));

        $doAnimal = $this->como($this->token)->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}&animal_id={$ids[2]}")->assertOk();
        $this->assertSame([$primeiro], array_map(fn ($m) => (int) $m['id'], $doAnimal->json('movimentos')));

        $doLote = $this->como($this->token)->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}&lote_id={$lote}")->assertOk();
        $this->assertSame([$primeiro], array_map(fn ($m) => (int) $m['id'], $doLote->json('movimentos')));
    }
}
