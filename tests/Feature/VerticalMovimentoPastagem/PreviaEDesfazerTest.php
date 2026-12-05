<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Models\Lote;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\VendaService;
use DomainException;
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

    private function piqueteComCapacidade(string $nome, int $media): int
    {
        $id = $this->piquete($nome, 30);
        DB::table('piquetes')->where('id', $id)->update(['capacidade_media' => $media]);

        return $id;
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
        $this->situacaoAMao($brejo, 'vedado', '2026-03-10');

        $this->assertRecusa(
            $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 9], ['piquete_id' => $brejo]], null, null, ['reabrir' => [$brejo]]),
            'Só há 3 animais no lote.'
        );
        $this->assertRecusa(
            $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-06'),
            'A data não pode ser depois de hoje.'
        );
        $this->assertRecusa(
            $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 1], ['piquete_id' => $acude]]),
            'Escolha cada piquete uma vez só.'
        );
        $this->assertSame('vedado', DB::table('piquetes')->where('id', $brejo)->value('situacao_manual'), 'a prévia não reabre nada');
    }

    public function test_previa_para_piquete_com_situacao_a_mao_sem_reabrir_mostra_a_situacao_e_a_gravacao_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $brejo = $this->piquete('Brejo', 30);
        $this->situacaoAMao($brejo, 'vedado', '2026-03-10');

        $previa = $this->previa($this->selecaoLote($lote), [['piquete_id' => $brejo]])->assertOk();
        $this->previa($this->selecaoLote($lote), [['piquete_id' => $acude]])->assertOk()->assertJsonPath('destinos.0.situacao_manual', null);

        $this->assertSame(['codigo' => 'vedado', 'desde' => '2026-03-10'], $this->destinosPorPiquete($previa)[$brejo]['situacao_manual']);
        $this->assertRecusa($this->mover($this->selecaoLote($lote), [['piquete_id' => $brejo]]), 'Confirme a abertura do piquete Brejo.');
        $this->assertSame(0, $this->totalDeMovimentos());
        $this->assertNull($this->piqueteDe($ids[0]));
    }

    public function test_previa_traz_a_selecao_as_cabecas_adultas_depois_a_capacidade_o_acima_e_os_que_ficam(): void
    {
        $this->configurarFazenda(['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.40, 'conta_jovem' => 0.50]);
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote da conta'])->id;
        $jovens = $this->animais(6, ['lote_id' => $lote, 'categoria' => 'jovem']);
        $acude = $this->piqueteComCapacidade('Açude', 10);
        $grota = $this->piqueteComCapacidade('Grota', 2);
        $sede = $this->piqueteComCapacidade('Sede', 8);
        $this->noPiquete($this->animais(4, ['categoria' => 'adulto']), $acude);
        $this->noPiquete($this->animais(2, ['categoria' => 'adulto']), $grota);
        // Um dos jovens já está na Sede: ele fica onde está.
        $this->noPiquete([$jovens[5]], $sede);

        $r = $this->previa($this->selecaoLote($lote), [
            ['piquete_id' => $acude, 'quantidade' => 4],
            ['piquete_id' => $grota, 'quantidade' => 1],
            ['piquete_id' => $sede],
        ])->assertOk();

        $this->assertEqualsWithDelta(3.0, $r->json('selecao.cabecas_adultas'), 0.001);
        $this->assertSame(6, $r->json('selecao.quantidade'));
        $d = $this->destinosPorPiquete($r);
        $this->assertSame(array_slice($jovens, 0, 4), array_map('intval', $d[$acude]['animal_ids']));
        $this->assertSame(4, $d[$acude]['quantidade']);
        $this->assertEqualsWithDelta(6.0, $d[$acude]['cabecas_adultas_depois'], 0.001, '4 adultos + 4 jovens a 0,5');
        $this->assertSame(10, $d[$acude]['capacidade_hoje']);
        $this->assertFalse($d[$acude]['acima']);
        $this->assertEqualsWithDelta(2.5, $d[$grota]['cabecas_adultas_depois'], 0.001, '2 adultos + 1 jovem a 0,5');
        $this->assertSame(2, $d[$grota]['capacidade_hoje']);
        $this->assertTrue($d[$grota]['acima']);
        $this->assertSame([$jovens[4]], array_map('intval', $d[$grota]['animal_ids']));
        // O último jovem já está na Sede: o destino fica sem ninguém para entrar.
        $this->assertSame([], $d[$sede]['animal_ids']);
        $this->assertSame(0, $d[$sede]['quantidade']);
        $this->assertNull($d[$sede]['descanso']);
        $this->assertEqualsWithDelta(0.5, $d[$sede]['cabecas_adultas_depois'], 0.001, 'só o que já estava lá');
        $this->assertSame([$jovens[5]], array_map('intval', $r->json('ficam')));
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_previa_sem_a_conta_das_categorias_deixa_os_nulos(): void
    {
        $this->configurarFazenda(['capacidade_estacao' => 'media_ano']);
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote sem conta'])->id;
        $this->animais(3, ['lote_id' => $lote, 'categoria' => 'bezerro']);
        $retiro = $this->piqueteComCapacidade('Retiro', 12);

        $r = $this->previa($this->selecaoLote($lote), [['piquete_id' => $retiro]])->assertOk();

        $this->assertNull($r->json('selecao.cabecas_adultas'));
        $this->assertNull($r->json('destinos.0.cabecas_adultas_depois'));
        $this->assertFalse($r->json('destinos.0.acima'));
        $this->assertSame(3, $r->json('destinos.0.quantidade'));
        $this->assertSame([], $r->json('ficam'));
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

        $r = $this->desfazer($movimento, 'desfaz-1')->assertOk();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('movimento.id', $movimento);
        $this->assertNotNull($r->json('movimento.desfeito.em'));
        $this->assertFalse($r->json('movimento.pode_desfazer'));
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

        $this->assertRecusa($r, "Este movimento não se desfaz: o boi nº {$ids[1]} já saiu da fazenda.");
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

        $this->assertRecusa($r, "Este movimento não se desfaz: o boi nº {$ids[0]} já foi movido de novo.");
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

        $this->desfazer($movimento, 'desfaz-igual')->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame($desfeitoEm, DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(1, $this->eventos('movimento_pastagem_desfeito'));
        $this->assertNull($this->piqueteDe($ids[0]));
    }

    // ---- o desfazer e o piquete de origem arquivado (DAp13, item 1) ---------------

    public function test_desfazer_com_a_origem_arquivada_e_recusado_ate_reativar(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $pasto = $this->piquete('Pasto Velho', 30);
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($ids, $pasto);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $this->arquivamento($pasto, 'arquivar', 'arq-pasto')->assertOk();
        $frase = 'Este movimento não se desfaz: o piquete Pasto Velho está arquivado. Reative o piquete Pasto Velho para desfazer.';

        $this->assertRecusa($this->desfazer($movimento, 'desfaz-1'), $frase);

        foreach ($ids as $id) {
            $this->assertSame($acude, $this->piqueteDe($id));
        }
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(0, $this->eventos('movimento_pastagem_desfeito'));
        $lido = collect($this->como($this->token)->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}")->assertOk()->json('movimentos'))
            ->firstWhere('id', $movimento);
        $this->assertFalse($lido['pode_desfazer']);
        $this->assertSame($frase, $lido['motivo_nao_desfaz']);

        $this->arquivamento($pasto, 'reativar', 'reat-pasto')->assertOk();
        $this->desfazer($movimento, 'desfaz-2')->assertOk();
        foreach ($ids as $id) {
            $this->assertSame($pasto, $this->piqueteDe($id));
        }
    }

    public function test_desfazer_com_um_vendido_e_a_origem_arquivada_vale_a_frase_da_venda(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $pasto = $this->piquete('Pasto Velho', 30);
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($ids, $pasto);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $this->arquivamento($pasto, 'arquivar', 'arq-pasto')->assertOk();
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[1]], 2750.00, '2026-12-03 09:00:00', 'venda-do-garrote');

        $r = $this->desfazer($movimento, 'desfaz-1');

        $this->assertRecusa($r, "Este movimento não se desfaz: o boi nº {$ids[1]} já saiu da fazenda.");
    }

    public function test_desfazer_com_duas_origens_arquivadas_fala_da_de_menor_id(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $cerrado = $this->piquete('Cerrado', 30);
        $pasto = $this->piquete('Pasto Velho', 30);
        $acude = $this->piquete('Açude', 30);
        // O animal de menor id está no piquete de maior id.
        $this->noPiquete([$ids[0]], $pasto);
        $this->noPiquete([$ids[1]], $cerrado);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $this->arquivamento($pasto, 'arquivar', 'arq-pasto')->assertOk();
        $this->arquivamento($cerrado, 'arquivar', 'arq-grota')->assertOk();

        $r = $this->desfazer($movimento, 'desfaz-1');

        $this->assertRecusa($r, 'Este movimento não se desfaz: o piquete Cerrado está arquivado. Reative o piquete Cerrado para desfazer.');
    }

    public function test_desfazer_com_a_chave_do_proprio_mover_recusa_sem_mudar_nada(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-01', 'chave-do-mover')->assertCreated();
        $movimento = (int) DB::table('movimentos_pastagem')->value('id');

        $r = $this->desfazer($movimento, 'chave-do-mover');

        $this->assertRecusa($r, 'Esta chave já foi usada em outra ação.');
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(0, $this->eventos('movimento_pastagem_desfeito'));
    }

    public function test_desfazer_movimento_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda, , $tokenDeles] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');

        $comAFazendaDeles = $this->desfazer($movimento, 'desfaz-1', $tokenDeles, $outraFazenda);
        $comAMinhaFazenda = $this->desfazer($movimento, 'desfaz-2', $tokenDeles, $this->fazenda);

        $this->assertRecusa($comAFazendaDeles, 'Movimento não encontrado.');
        // Usuário sem relação com a minha fazenda: a recusa da casa, que o mover também dá (DAp13, item 5).
        $comAMinhaFazenda->assertStatus(422);
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
    }

    public function test_desfazer_devolve_a_situacao_a_mao_que_o_movimento_abriu(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $brejo = $this->piquete('Brejo', 30);
        $this->situacaoAMao($brejo, 'vedado', '2026-03-10');
        $movimento = (int) $this->mover($this->selecaoLote($lote), [['piquete_id' => $brejo]], '2026-12-01', null, ['reabrir' => [$brejo]])->assertCreated()->json('movimento.id');
        $this->assertNull(DB::table('piquetes')->where('id', $brejo)->value('situacao_manual'));

        $this->desfazer($movimento, 'desfaz-brejo')->assertOk();

        $piquete = DB::table('piquetes')->where('id', $brejo)->first();
        $this->assertSame('vedado', $piquete->situacao_manual);
        $this->assertSame('2026-03-10', $this->dia($piquete->situacao_manual_desde));
        $linhas = $this->historicoDoPiquete($brejo, 'situacao');
        $this->assertCount(1, $linhas);
        $this->assertSame("desfaz-brejo:situacao:{$brejo}", $linhas[0]->chave_idempotencia);
        $this->assertSame($this->dono, (int) $linhas[0]->usuario_id);
        $this->assertSame($movimento, (int) $linhas[0]->alteracoes['movimento_desfeito_id']);
        $this->assertSame([null, 'vedado'], $linhas[0]->alteracoes['situacao_manual']);
        $evento = DB::table('eventos_dominio')->where('fazenda_id', $this->fazenda)->where('tipo', 'movimento_pastagem_desfeito')->first();
        $devolvidas = json_decode($evento->payload, true)['situacoes_devolvidas'];
        $this->assertCount(1, $devolvidas);
        $this->assertStringContainsString((string) $brejo, json_encode($devolvidas));
        $this->assertNull($this->piqueteDe($ids[0]));
    }

    public function test_desfazer_nao_devolve_a_situacao_se_ela_mudou_depois_do_movimento(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $baixada = $this->piquete('Baixada', 30);
        $this->situacaoAMao($baixada, 'reforma', '2026-11-04');
        $movimento = (int) $this->mover($this->selecaoLote($lote), [['piquete_id' => $baixada]], '2026-12-01', null, ['reabrir' => [$baixada]])->assertCreated()->json('movimento.id');
        // Depois do movimento alguém pôs o piquete como queimado.
        $this->situacaoAMao($baixada, 'queimado', '2026-12-03');

        $this->desfazer($movimento, 'desfaz-baixada')->assertOk();

        $piquete = DB::table('piquetes')->where('id', $baixada)->first();
        $this->assertSame('queimado', $piquete->situacao_manual, 'fica a de agora');
        $this->assertSame('2026-12-03', $this->dia($piquete->situacao_manual_desde));
        $this->assertSame([], $this->historicoDoPiquete($baixada, 'situacao'));
        $evento = DB::table('eventos_dominio')->where('fazenda_id', $this->fazenda)->where('tipo', 'movimento_pastagem_desfeito')->first();
        $this->assertSame([], json_decode($evento->payload, true)['situacoes_devolvidas']);
    }

    public function test_desfazer_com_outro_mover_gravado_entre_a_leitura_de_fora_e_a_transacao_recusa(): void
    {
        // DAp15: o desfazer lê só ids fora da transação; o que decide (o "movido de novo") se lê
        // depois das travas. O outro mover entra pelo DB::listen, na leitura de fora.
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');

        $feito = false;
        DB::listen(function ($consulta) use (&$feito, $ids, $grota) {
            if (! $feito && str_starts_with(strtolower($consulta->sql), 'select') && str_contains($consulta->sql, 'movimento_pastagem_animais')) {
                $feito = true;
                app(MovimentoPastagemService::class)->mover($this->dono, $this->fazenda, [
                    'data' => '2026-12-05', 'chave_idempotencia' => 'outro-mover',
                    'selecao' => $this->selecaoAnimais($ids), 'destinos' => [['piquete_id' => $grota]],
                ]);
            }
        });

        try {
            app(MovimentoPastagemService::class)->desfazer($this->dono, $this->fazenda, $movimento, 'desfaz-na-corrida');
            $this->fail('o desfazer devia ser recusado');
        } catch (DomainException $e) {
            $this->assertSame("Este movimento não se desfaz: o boi nº {$ids[0]} já foi movido de novo.", $e->getMessage());
        }

        $this->assertTrue($feito, 'o_outro_mover_foi_gravado_na_leitura_de_fora');
        $this->assertSame($grota, $this->piqueteDe($ids[0]));
        $this->assertSame($grota, $this->piqueteDe($ids[1]));
        $this->assertNull(DB::table('movimentos_pastagem')->where('id', $movimento)->value('desfeito_em'));
        $this->assertSame(0, $this->eventos('movimento_pastagem_desfeito'));
    }
}
