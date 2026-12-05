<?php

namespace Tests\Feature\VerticalPastagem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * A situação calculada do piquete (DAp6, INV-069): Em uso, Em descanso ou
 * Disponível, lida da linha do tempo dos movimentos e das saídas da
 * fazenda; nada é guardado. Hoje fixo em 10/12/2026. Os códigos são
 * em_uso, em_descanso, disponivel (e reforma, vedado, queimado à mão).
 */
class SituacaoDoPiqueteTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Fazenda Boa Esperança', 'ze@boaesperanca.com');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sit(int $piquete): array
    {
        return $this->situacaoDe($this->token, $this->fazenda, $piquete);
    }

    public function test_piquete_que_nunca_recebeu_gado_esta_disponivel(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Virgem', ['dias_descanso' => 20]);

        $situacao = $this->sit($piquete);

        $this->assertSame('disponivel', $situacao['codigo']);
        $this->assertNull($situacao['desde']);
        $this->assertNull($situacao['dias']);
        $this->assertSame(20, $situacao['prazo'], 'nunca usado: o prazo é o dias_descanso');
    }

    public function test_piquete_com_animais_esta_em_uso_com_os_dias_desde_a_entrada(): void
    {
        $a = $this->piquete($this->fazenda, 'Em Uso Nove', ['dias_descanso' => 20, 'dias_uso' => 7]);
        $b = $this->piquete($this->fazenda, 'Em Uso Vinte', ['dias_descanso' => 20, 'dias_uso' => 12]);
        $this->mover($this->fazenda, $this->dono, '2026-12-01', $a, $this->animaisEm($this->fazenda, null, 3));
        $this->mover($this->fazenda, $this->dono, '2026-11-20', $b, $this->animaisEm($this->fazenda, null, 5));

        $sa = $this->sit($a);
        $sb = $this->sit($b);

        $this->assertSame('em_uso', $sa['codigo']);
        $this->assertSame('2026-12-01', $sa['desde']);
        $this->assertSame(9, $sa['dias']);
        $this->assertSame(7, $sa['prazo'], 'em uso: o prazo é o dias_uso');
        $this->assertSame('em_uso', $sb['codigo']);
        $this->assertSame('2026-11-20', $sb['desde']);
        $this->assertSame(20, $sb['dias']);
        $this->assertSame(12, $sb['prazo']);
    }

    public function test_vazio_pelo_movimento_fica_em_descanso_com_os_dias_e_vira_disponivel_no_prazo(): void
    {
        $recente = $this->piquete($this->fazenda, 'Saiu Dia 1', ['dias_descanso' => 20]);
        $noPrazo = $this->piquete($this->fazenda, 'Saiu Dia 20', ['dias_descanso' => 20]);
        $antigo = $this->piquete($this->fazenda, 'Saiu Dia 10 do Mês Passado', ['dias_descanso' => 20]);
        $para = $this->piquete($this->fazenda, 'Destino Comum');

        foreach ([[$recente, '2026-12-01'], [$noPrazo, '2026-11-20'], [$antigo, '2026-11-10']] as [$piquete, $saida]) {
            $animais = $this->animaisEm($this->fazenda, null, 2);
            $this->mover($this->fazenda, $this->dono, '2026-11-01', $piquete, $animais);
            $this->mover($this->fazenda, $this->dono, $saida, $para, $animais, $piquete);
        }

        $r = $this->sit($recente);
        $this->assertSame('em_descanso', $r['codigo']);
        $this->assertSame('2026-12-01', $r['desde']);
        $this->assertSame(9, $r['dias']);
        $this->assertSame(20, $r['prazo']);

        $n = $this->sit($noPrazo);
        $this->assertSame('disponivel', $n['codigo'], 'os_dias_vazio_chegam_ao_prazo');
        $this->assertSame(20, $n['dias']);

        $a = $this->sit($antigo);
        $this->assertSame('disponivel', $a['codigo']);
        $this->assertSame(30, $a['dias']);
    }

    public function test_vazio_pela_venda_fica_em_descanso_desde_a_data_da_saida_do_ultimo_animal(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Vendido', ['dias_descanso' => 15]);
        $animais = $this->animaisEm($this->fazenda, null, 3);
        $this->mover($this->fazenda, $this->dono, '2026-11-01', $piquete, $animais);

        $this->sairDaFazenda([$animais[0]], '2026-11-25');
        $this->assertSame('em_uso', $this->sit($piquete)['codigo'], 'ainda_ha_dois_animais');

        $this->sairDaFazenda([$animais[1]], '2026-12-04', 'morto');
        $this->sairDaFazenda([$animais[2]], '2026-12-02');

        $situacao = $this->sit($piquete);
        $this->assertSame('em_descanso', $situacao['codigo']);
        $this->assertSame('2026-12-04', $situacao['desde']);
        $this->assertSame(6, $situacao['dias']);
        $this->assertSame(15, $situacao['prazo']);
    }

    public function test_sem_prazo_informado_o_vazio_fica_em_descanso_com_o_prazo_nulo(): void
    {
        $semPrazo = $this->piquete($this->fazenda, 'Sem Prazo');
        $nuncaUsado = $this->piquete($this->fazenda, 'Sem Prazo Nunca Usado');
        $para = $this->piquete($this->fazenda, 'Outro Pasto');
        $animais = $this->animaisEm($this->fazenda, null, 2);
        $this->mover($this->fazenda, $this->dono, '2026-10-01', $semPrazo, $animais);
        $this->mover($this->fazenda, $this->dono, '2026-12-05', $para, $animais, $semPrazo);

        $situacao = $this->sit($semPrazo);

        $this->assertSame('em_descanso', $situacao['codigo']);
        $this->assertSame(5, $situacao['dias']);
        $this->assertNull($situacao['prazo']);
        $this->assertSame('disponivel', $this->sit($nuncaUsado)['codigo']);
    }

    public function test_movimento_desfeito_nao_conta(): void
    {
        $origem = $this->piquete($this->fazenda, 'Origem do Desfeito', ['dias_descanso' => 20]);
        $destino = $this->piquete($this->fazenda, 'Destino do Desfeito', ['dias_descanso' => 20]);
        $animais = $this->animaisEm($this->fazenda, null, 4);
        $this->mover($this->fazenda, $this->dono, '2026-12-01', $origem, $animais);
        $this->mover($this->fazenda, $this->dono, '2026-12-06', $destino, $animais, $origem, true);

        $o = $this->sit($origem);
        $this->assertSame('em_uso', $o['codigo']);
        $this->assertSame('2026-12-01', $o['desde']);
        $this->assertSame(9, $o['dias']);
        $this->assertSame('disponivel', $this->sit($destino)['codigo'], 'o_destino_so_recebeu_um_movimento_desfeito');
    }

    public function test_entrada_desfeita_num_piquete_vazio_nao_zera_o_descanso(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Reentrada Desfeita', ['dias_descanso' => 25]);
        $para = $this->piquete($this->fazenda, 'Pasto de Passagem');
        $animais = $this->animaisEm($this->fazenda, null, 2);
        $this->mover($this->fazenda, $this->dono, '2026-11-01', $piquete, $animais);
        $this->mover($this->fazenda, $this->dono, '2026-11-30', $para, $animais, $piquete);
        $this->mover($this->fazenda, $this->dono, '2026-12-07', $piquete, $animais, $para, true);

        $situacao = $this->sit($piquete);

        $this->assertSame('em_descanso', $situacao['codigo']);
        $this->assertSame('2026-11-30', $situacao['desde']);
        $this->assertSame(10, $situacao['dias']);
    }

    public function test_a_correcao_da_venda_volta_o_piquete_a_em_uso(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Venda Corrigida', ['dias_descanso' => 12]);
        $animais = $this->animaisEm($this->fazenda, null, 2);
        $this->mover($this->fazenda, $this->dono, '2026-11-01', $piquete, $animais);
        $this->sairDaFazenda($animais, '2026-12-01');

        $this->assertSame('em_descanso', $this->sit($piquete)['codigo']);

        $this->devolverAoAtivo($animais);

        $situacao = $this->sit($piquete);
        $this->assertSame('em_uso', $situacao['codigo']);
        $this->assertSame('2026-11-01', $situacao['desde']);
        $this->assertSame(39, $situacao['dias']);
    }

    public function test_a_situacao_a_mao_vale_mais_que_o_calculo_inclusive_com_animais(): void
    {
        $vedado = $this->piquete($this->fazenda, 'Vedado com Gado', [
            'dias_descanso' => 20, 'situacao_manual' => 'vedado', 'situacao_manual_desde' => '2026-11-25',
        ]);
        $this->mover($this->fazenda, $this->dono, '2026-12-01', $vedado, $this->animaisEm($this->fazenda, null, 2));
        $reforma = $this->piquete($this->fazenda, 'Em Reforma', ['situacao_manual' => 'reforma', 'situacao_manual_desde' => '2026-12-08']);

        $v = $this->sit($vedado);
        $this->assertSame('vedado', $v['codigo']);
        $this->assertSame('2026-11-25', $v['desde']);
        $this->assertSame(15, $v['dias']);
        $r = $this->sit($reforma);
        $this->assertSame('reforma', $r['codigo']);
        $this->assertSame(2, $r['dias']);
    }

    public function test_so_conta_animal_ativo_e_so_os_da_fazenda(): void
    {
        [$outraFazenda, $outroDono, $tokenAlheio] = $this->fazendaComDono('Chácara do Vale', 'vale@chacara.com');
        $meu = $this->piquete($this->fazenda, 'Meu Pasto', ['dias_descanso' => 20]);
        $alheio = $this->piquete($outraFazenda, 'Pasto Alheio', ['dias_descanso' => 20]);
        $this->mover($outraFazenda, $outroDono, '2026-12-02', $alheio, $this->animaisEm($outraFazenda, null, 6));

        $this->assertSame('disponivel', $this->sit($meu)['codigo']);
        $lista = $this->como($tokenAlheio)->getJson("/api/piquetes?fazenda_id={$outraFazenda}")->assertOk()->json('piquetes');
        $this->assertSame('em_uso', $lista[0]['situacao']['codigo']);
        $this->assertCount(1, $lista);
    }

    public function test_o_detalhe_do_piquete_traz_a_mesma_situacao_e_os_animais_de_agora(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Detalhe', ['dias_descanso' => 20]);
        $para = $this->piquete($this->fazenda, 'Detalhe Destino');
        $lote = $this->lote($this->fazenda, 'Garrotes do Detalhe');
        $ficam = $this->animaisEm($this->fazenda, null, 2, ['lote_id' => $lote]);
        $saem = $this->animaisEm($this->fazenda, null, 1);
        $this->mover($this->fazenda, $this->dono, '2026-12-03', $piquete, array_merge($ficam, $saem));
        $this->mover($this->fazenda, $this->dono, '2026-12-06', $para, $saem, $piquete);

        $resposta = $this->como($this->token)->getJson("/api/piquetes/{$piquete}?fazenda_id={$this->fazenda}")->assertOk();

        $resposta->assertJsonPath('piquete.situacao.codigo', 'em_uso');
        $resposta->assertJsonPath('piquete.situacao.dias', 7);
        $this->assertEqualsCanonicalizing($ficam, collect($resposta->json('piquete.animais'))->pluck('id')->all());
        $this->assertNotEmpty($resposta->json('piquete.historico'));
        foreach ($resposta->json('piquete.animais') as $animal) {
            $this->assertArrayHasKey('lote', $animal);
            $this->assertSame(['id' => $lote, 'nome' => 'Garrotes do Detalhe'], $animal['lote']);
        }
        $solto = $this->animalEm($this->fazenda, $piquete);
        $depois = $this->como($this->token)->getJson("/api/piquetes/{$piquete}?fazenda_id={$this->fazenda}")->json('piquete.animais');
        $this->assertNull(collect($depois)->firstWhere('id', $solto)['lote'], 'sem lote: lote nulo');
    }
}
