<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAp7 (PG04): a prévia (igual à gravação, sem gravar) e o desfazer (PAS9).
 */
class PreviaEDesfazerTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    /** @return array<int,array<string,mixed>> os destinos da resposta, por piquete_id */
    private function destinosPorPiquete($resposta): array
    {
        $porPiquete = [];
        foreach ($resposta->json('destinos') as $d) {
            $porPiquete[(int) $d['piquete_id']] = $d;
        }

        return $porPiquete;
    }

    // ---- a prévia --------------------------------------------------------------

    public function test_previa_nao_grava_nada(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);

        $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 3], ['piquete_id' => $grota]])->assertOk();

        $this->assertSame(0, $this->totalDeMovimentos());
        $this->assertSame(0, DB::table('movimento_pastagem_destinos')->count());
        $this->assertSame(0, DB::table('movimento_pastagem_animais')->count());
        $this->assertSame(0, $this->eventos('animais_movidos'));
        foreach ($ids as $id) {
            $this->assertNull($this->piqueteDe($id));
        }
    }

    public function test_previa_e_igual_a_gravacao_nos_animais_e_no_descanso(): void
    {
        [$a] = $this->loteCom(2, 'Lote A');
        [$b, $ids] = $this->loteCom(5, 'Lote B');
        $usado = $this->piquete('Usado', 30);
        $novo = $this->piquete('Novo', 22);
        $parque = $this->piquete('Parque', 30);
        $this->moverLoteEm($a, $usado, '2026-10-01');
        $this->moverLoteEm($a, $parque, '2026-11-25');
        $selecao = $this->selecaoLote($b);
        $destinos = [['piquete_id' => $novo, 'quantidade' => 2], ['piquete_id' => $usado]];

        $previa = $this->previa($selecao, $destinos)->assertOk();
        $gravado = $this->mover($selecao, $destinos)->assertCreated();

        $movimento = (int) $gravado->json('movimento.id');
        $porPiquete = $this->destinosPorPiquete($previa);
        $this->assertSame([$ids[0], $ids[1]], array_map('intval', $porPiquete[$novo]['animal_ids']));
        $this->assertSame([$ids[2], $ids[3], $ids[4]], array_map('intval', $porPiquete[$usado]['animal_ids']));
        foreach ([$novo, $usado] as $piquete) {
            $linha = $this->destinoDo($movimento, $piquete);
            $this->assertSame($linha->descanso, $porPiquete[$piquete]['descanso']);
            $this->assertSame($linha->dias_vazio === null ? null : (int) $linha->dias_vazio, $porPiquete[$piquete]['dias_vazio']);
            $this->assertSame($linha->prazo_descanso === null ? null : (int) $linha->prazo_descanso, $porPiquete[$piquete]['prazo_descanso']);
        }
        $this->assertSame('primeira_entrada', $porPiquete[$novo]['descanso']);
        $this->assertSame('interrompido', $porPiquete[$usado]['descanso']);
        $this->assertSame(10, $porPiquete[$usado]['dias_vazio']);
        $this->assertSame(30, $porPiquete[$usado]['prazo_descanso']);
    }

    public function test_previa_tem_as_mesmas_recusas_da_gravacao(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $brejo = $this->piquete('Brejo', 30);
        DB::table('piquetes')->where('id', $brejo)->update(['situacao_manual' => 'vedado', 'situacao_manual_desde' => '2026-03-10']);

        $this->assertRecusa(
            $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 9], ['piquete_id' => $brejo]], null, null, ['reabrir' => [$brejo]]),
            'Só há 3'
        );
        $this->assertRecusa($this->previa($this->selecaoLote($lote), [['piquete_id' => $brejo]]), 'O Brejo está vedado. Confirme para abrir.');
        $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-06')->assertStatus(422);
        $this->assertSame('vedado', DB::table('piquetes')->where('id', $brejo)->value('situacao_manual'), 'a prévia não reabre nada');
    }

    public function test_previa_nao_gasta_a_chave(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude]], null, 'mesma-chave')->assertOk();
        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], null, 'mesma-chave')->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $this->assertSame(1, $this->totalDeMovimentos());
    }

    // ---- o desfazer ----------------------------------------------------------

    public function test_desfazer_devolve_cada_animal_a_origem_inclusive_na_divisao(): void
    {
        [$lote, $ids] = $this->loteCom(5, 'Garrotes divididos');
        $pasto = $this->piquete('Pasto Velho', 30);
        $acude = $this->piquete('Açude', 30);
        $cerrado = $this->piquete('Cerrado', 30);
        $this->noPiquete([$ids[0], $ids[1], $ids[2]], $pasto);
        $movimento = (int) $this->mover($this->selecaoLote($lote), [
            ['piquete_id' => $acude, 'quantidade' => 4],
            ['piquete_id' => $cerrado],
        ])->assertCreated()->json('movimento.id');
        Carbon::setTestNow('2026-12-05 11:30:00');

        $this->desfazer($movimento, 'desfaz-1')->assertOk();

        $this->assertSame($pasto, $this->piqueteDe($ids[0]));
        $this->assertSame($pasto, $this->piqueteDe($ids[2]));
        $this->assertNull($this->piqueteDe($ids[3]), 'ele estava sem piquete antes');
        $this->assertNull($this->piqueteDe($ids[4]));
        $linha = DB::table('movimentos_pastagem')->where('id', $movimento)->first();
        $this->assertNotNull($linha->desfeito_em);
        $this->assertSame($this->dono, (int) $linha->desfeito_por);
        $this->assertSame(5, DB::table('movimento_pastagem_animais')->where('movimento_id', $movimento)->count(), 'nada se apaga');
        $this->assertSame(1, $this->eventos('movimento_pastagem_desfeito'));
        $this->assertSame($lote, (int) DB::table('animais')->where('id', $ids[0])->value('lote_id'), 'desfazer o movimento não mexe no lote');
    }

    public function test_desfazer_recusa_depois_da_venda_de_um_animal(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[1]], 2750.00, '2026-12-03 09:00:00', 'venda-do-garrote');

        $r = $this->desfazer($movimento, 'desfaz-1');

        $this->assertRecusa($r, "nº {$ids[1]}");
        $this->assertRecusa($r, 'já saiu da fazenda: este movimento não se desfaz.');
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertSame($acude, $this->piqueteDe($ids[2]));
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(0, $this->eventos('movimento_pastagem_desfeito'));
    }

    public function test_desfazer_recusa_depois_de_outro_movimento_e_vale_na_ordem_inversa(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $primeiro = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $segundo = $this->moverAnimaisEm([$ids[0], $ids[1]], $grota, '2026-12-03');

        $r = $this->desfazer($primeiro, 'desfaz-primeiro');

        $this->assertRecusa($r, 'já foi movido de novo');
        $this->assertSame($grota, $this->piqueteDe($ids[0]));
        $this->assertSame($acude, $this->piqueteDe($ids[3]));

        $this->desfazer($segundo, 'desfaz-segundo')->assertOk();
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->desfazer($primeiro, 'desfaz-primeiro-de-novo')->assertOk();
        foreach ($ids as $id) {
            $this->assertNull($this->piqueteDe($id));
        }
    }

    public function test_desfazer_movimento_ja_desfeito_com_outra_chave_recusa(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $this->desfazer($movimento, 'desfaz-1')->assertOk();

        $this->assertRecusa($this->desfazer($movimento, 'desfaz-2'), 'Este movimento já foi desfeito.');
        $this->assertSame(1, $this->eventos('movimento_pastagem_desfeito'));
    }

    public function test_desfazer_com_a_mesma_chave_nao_tem_efeito(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $this->desfazer($movimento, 'desfaz-igual')->assertOk();
        $desfeitoEm = DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em');
        Carbon::setTestNow('2026-12-05 16:45:00');

        $this->desfazer($movimento, 'desfaz-igual')->assertOk();

        $this->assertSame($desfeitoEm, DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(1, $this->eventos('movimento_pastagem_desfeito'));
        $this->assertNull($this->piqueteDe($ids[0]));
    }

    public function test_desfazer_movimento_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda, , $tokenDeles] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');

        $comAFazendaDeles = $this->desfazer($movimento, 'desfaz-1', $tokenDeles, $outraFazenda);
        $comAMinhaFazenda = $this->desfazer($movimento, 'desfaz-2', $tokenDeles, $this->fazenda);

        $this->assertContains($comAFazendaDeles->getStatusCode(), [404, 422]);
        $comAMinhaFazenda->assertStatus(422);
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
    }
}
