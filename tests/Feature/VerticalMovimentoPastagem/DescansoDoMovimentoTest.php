<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * INV-040 (DAp7): o descanso conferido na data do movimento, pela linha do
 * tempo do piquete, e gravado em cada destino com os cinco valores
 * (cumprido, interrompido, ja_ocupado, primeira_entrada, sem_prazo).
 * Hoje é 05/12/2026.
 */
class DescansoDoMovimentoTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    public function test_piquete_que_nunca_recebeu_gado_grava_primeira_entrada(): void
    {
        [$lote] = $this->loteCom(3, 'Garrotes novos');
        $acude = $this->piquete('Açude', 30);

        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-05');

        $destino = $this->destinoDo($movimento, $acude);
        $this->assertSame('primeira_entrada', $destino->descanso);
        $this->assertNull($destino->dias_vazio);
    }

    public function test_descanso_cumprido_no_limite_do_prazo(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(3, 'Lote B');
        $cerrado = $this->piquete('Cerrado', 25);
        $outro = $this->piquete('Outro', 25);
        $this->moverLoteEm($a, $cerrado, '2026-10-01');
        $this->moverLoteEm($a, $outro, '2026-11-10');

        $movimento = $this->moverLoteEm($b, $cerrado, '2026-12-05');

        $destino = $this->destinoDo($movimento, $cerrado);
        $this->assertSame('cumprido', $destino->descanso);
        $this->assertSame(25, (int) $destino->dias_vazio);
        $this->assertSame(25, (int) $destino->prazo_descanso);
    }

    public function test_entrada_antes_do_prazo_grava_interrompido_com_os_dias_e_o_prazo(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(4, 'Lote B');
        $brejo = $this->piquete('Brejo', 30);
        $outro = $this->piquete('Outro', 30);
        $this->moverLoteEm($a, $brejo, '2026-10-15');
        $this->moverLoteEm($a, $outro, '2026-11-21');

        $movimento = $this->moverLoteEm($b, $brejo, '2026-12-05');

        $destino = $this->destinoDo($movimento, $brejo);
        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(14, (int) $destino->dias_vazio);
        $this->assertSame(30, (int) $destino->prazo_descanso);
    }

    public function test_o_descanso_e_conferido_na_data_do_movimento_e_nao_na_de_hoje(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(2, 'Lote B');
        $grota = $this->piquete('Grota', 30);
        $outro = $this->piquete('Outro', 30);
        $this->moverLoteEm($a, $grota, '2026-10-01');
        $this->moverLoteEm($a, $outro, '2026-11-01');

        // Aconteceu em 20/11: 19 dias vazio (hoje, 05/12, seriam 34 e daria cumprido).
        $movimento = $this->moverLoteEm($b, $grota, '2026-11-20');

        $destino = $this->destinoDo($movimento, $grota);
        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(19, (int) $destino->dias_vazio);
    }

    public function test_piquete_sem_prazo_grava_sem_prazo(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(2, 'Lote B');
        $baixada = $this->piquete('Baixada', 30);
        $outro = $this->piquete('Outro', 30);
        $this->moverLoteEm($a, $baixada, '2026-10-01');
        $this->moverLoteEm($a, $outro, '2026-11-26');
        DB::table('piquetes')->where('id', $baixada)->update(['dias_descanso' => null]);

        $movimento = $this->moverLoteEm($b, $baixada, '2026-12-05');

        $destino = $this->destinoDo($movimento, $baixada);
        $this->assertSame('sem_prazo', $destino->descanso);
        $this->assertNull($destino->prazo_descanso);
    }

    public function test_piquete_com_animais_dentro_grava_ja_ocupado(): void
    {
        [$lote] = $this->loteCom(3, 'Garrotes');
        $soltos = $this->animais(2);
        $sede = $this->piquete('Sede', 40);
        $this->noPiquete($soltos, $sede);

        $movimento = $this->moverLoteEm($lote, $sede, '2026-12-05');

        $destino = $this->destinoDo($movimento, $sede);
        $this->assertSame('ja_ocupado', $destino->descanso);
        $this->assertNull($destino->dias_vazio);
    }

    /** O achado 2: o lote que sai com outro lote dentro não começa o descanso. */
    public function test_saida_de_um_lote_com_outro_dentro_nao_comeca_descanso(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(3, 'Lote B');
        [$c] = $this->loteCom(2, 'Lote C');
        $velho = $this->piquete('Curral Velho', 30);
        $destinoDoA = $this->piquete('Destino do A', 30);
        $this->moverLoteEm($a, $velho, '2026-10-01');
        $this->moverLoteEm($b, $velho, '2026-10-02');
        $this->moverLoteEm($a, $destinoDoA, '2026-11-20');

        $movimento = $this->moverLoteEm($c, $velho, '2026-12-02');

        $destino = $this->destinoDo($movimento, $velho);
        $this->assertSame('ja_ocupado', $destino->descanso, 'o lote B nunca saiu');
        $this->assertNull($destino->dias_vazio);
    }

    public function test_o_dia_vazio_e_o_da_saida_do_ultimo_animal(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(3, 'Lote B');
        [$d] = $this->loteCom(2, 'Lote D');
        $velho = $this->piquete('Curral Velho', 30);
        $paraOA = $this->piquete('Para o A', 30);
        $paraOB = $this->piquete('Para o B', 30);
        $this->moverLoteEm($a, $velho, '2026-10-01');
        $this->moverLoteEm($b, $velho, '2026-10-02');
        $this->moverLoteEm($a, $paraOA, '2026-11-05');
        $this->moverLoteEm($b, $paraOB, '2026-11-22');

        $movimento = $this->moverLoteEm($d, $velho, '2026-12-05');

        $destino = $this->destinoDo($movimento, $velho);
        $this->assertSame('interrompido', $destino->descanso, 'contando da saída do A (05/11) daria cumprido');
        $this->assertSame(13, (int) $destino->dias_vazio);
        $this->assertSame(30, (int) $destino->prazo_descanso);
    }

    public function test_cada_destino_da_divisao_grava_o_proprio_descanso(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(6, 'Lote B');
        $novo = $this->piquete('Novo', 30);
        $usado = $this->piquete('Usado', 20);
        $parqueDoA = $this->piquete('Parque do A', 30);
        $this->moverLoteEm($a, $usado, '2026-10-01');
        $this->moverLoteEm($a, $parqueDoA, '2026-11-25');

        $r = $this->mover($this->selecaoLote($b), [
            ['piquete_id' => $novo, 'quantidade' => 4],
            ['piquete_id' => $usado],
        ])->assertCreated();

        $movimento = (int) $r->json('movimento.id');
        $this->assertSame('primeira_entrada', $this->destinoDo($movimento, $novo)->descanso);
        $segundo = $this->destinoDo($movimento, $usado);
        $this->assertSame('interrompido', $segundo->descanso);
        $this->assertSame(10, (int) $segundo->dias_vazio);
        $this->assertSame(20, (int) $segundo->prazo_descanso);
    }

    public function test_movimento_desfeito_nao_conta_para_o_descanso(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b] = $this->loteCom(2, 'Lote B');
        $mangueira = $this->piquete('Mangueira', 30);
        $movimentoDoA = $this->moverLoteEm($a, $mangueira, '2026-12-01');
        $this->desfazer($movimentoDoA, 'desfaz-a')->assertOk();

        $movimento = $this->moverLoteEm($b, $mangueira, '2026-12-05');

        $this->assertSame('primeira_entrada', $this->destinoDo($movimento, $mangueira)->descanso);
    }

    public function test_troca_de_lugar_entre_dois_piquetes_grava_ja_ocupado_nos_dois(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->moverAnimaisEm([$ids[0], $ids[1]], $acude, '2026-12-01');
        $this->moverAnimaisEm([$ids[2], $ids[3]], $grota, '2026-12-02');
        $selecao = $this->selecaoLote($lote);
        $destinos = [['piquete_id' => $grota, 'quantidade' => 2], ['piquete_id' => $acude]];

        $previa = $this->previa($selecao, $destinos)->assertOk();
        $movimento = (int) $this->mover($selecao, $destinos)->assertCreated()->json('movimento.id');

        foreach ([$acude, $grota] as $piquete) {
            $destino = $this->destinoDo($movimento, $piquete);
            $this->assertSame('ja_ocupado', $destino->descanso);
            $this->assertNull($destino->dias_vazio);
        }
        foreach ($previa->json('destinos') as $d) {
            $this->assertSame('ja_ocupado', $d['descanso']);
            $this->assertNull($d['dias_vazio']);
        }
    }
}
