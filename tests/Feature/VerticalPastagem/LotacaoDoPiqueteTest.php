<?php

namespace Tests\Feature\VerticalPastagem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * A ocupação e a lotação do piquete (DAp6, INV-070): adulto e reprodutor
 * contam 1, bezerro e jovem contam o número configurado (0 a 1); a
 * capacidade de hoje vem da média ou das águas e seca pelo mês. Em cada
 * piquete da lista: ocupacao {por_categoria, por_lote, soltos,
 * cabecas_adultas, capacidade_hoje, acima} e faltam.
 */
class LotacaoDoPiqueteTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        [$this->fazenda, , $this->token] = $this->fazendaComDono('Fazenda Três Barras', 'tres@barras.com');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function piqueteLido(int $piquete): array
    {
        $lista = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk()->json('piquetes');

        return collect($lista)->firstWhere('id', $piquete);
    }

    private function povoar(int $piquete, array $porCategoria, array $extra = []): array
    {
        $ids = [];
        foreach ($porCategoria as $categoria => $quantidade) {
            $ids = array_merge($ids, $this->animaisEm($this->fazenda, $piquete, $quantidade, ['categoria' => $categoria === 'sem_categoria' ? null : $categoria] + $extra));
        }

        return $ids;
    }

    public function test_conta_adultos_e_reprodutores_inteiros_e_bezerros_e_jovens_pelo_numero_configurado(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.50, 'conta_jovem' => 0.75]);
        $cheio = $this->piquete($this->fazenda, 'Cheio', ['capacidade_media' => 10]);
        $folgado = $this->piquete($this->fazenda, 'Folgado', ['capacidade_media' => 20]);
        $this->povoar($cheio, ['adulto' => 4, 'reprodutor' => 1, 'bezerro' => 6, 'jovem' => 4]);
        $this->povoar($folgado, ['adulto' => 2, 'bezerro' => 3, 'jovem' => 1]);

        $c = $this->piqueteLido($cheio)['ocupacao'];
        $f = $this->piqueteLido($folgado)['ocupacao'];

        $this->assertSame(['adulto' => 4, 'reprodutor' => 1, 'bezerro' => 6, 'jovem' => 4], array_intersect_key($c['por_categoria'], array_flip(['adulto', 'reprodutor', 'bezerro', 'jovem'])));
        $this->assertEqualsWithDelta(11.0, $c['cabecas_adultas'], 0.001);
        $this->assertSame(10, $c['capacidade_hoje']);
        $this->assertTrue($c['acima']);
        $this->assertEqualsWithDelta(4.25, $f['cabecas_adultas'], 0.001);
        $this->assertSame(20, $f['capacidade_hoje']);
        $this->assertFalse($f['acima']);
        $this->assertSame([], $this->piqueteLido($cheio)['ocupacao']['faltam']);
    }

    public function test_sem_a_conta_de_bezerro_ou_jovem_a_lotacao_e_nula_e_a_falta_e_categorias(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.40]);
        $comJovem = $this->piquete($this->fazenda, 'Com Jovem', ['capacidade_media' => 15]);
        $soAdultos = $this->piquete($this->fazenda, 'So Adultos', ['capacidade_media' => 15]);
        $soBezerros = $this->piquete($this->fazenda, 'So Bezerros', ['capacidade_media' => 15]);
        $this->povoar($comJovem, ['adulto' => 3, 'jovem' => 2]);
        $this->povoar($soAdultos, ['adulto' => 7]);
        $this->povoar($soBezerros, ['bezerro' => 5]);

        $j = $this->piqueteLido($comJovem);
        $this->assertNull($j['ocupacao']['cabecas_adultas']);
        $this->assertContains('categorias', $j['ocupacao']['faltam']);
        $this->assertNotContains('capacidade', $j['ocupacao']['faltam']);
        $a = $this->piqueteLido($soAdultos);
        $this->assertEqualsWithDelta(7.0, $a['ocupacao']['cabecas_adultas'], 0.001);
        $this->assertNotContains('categorias', $a['ocupacao']['faltam']);
        $b = $this->piqueteLido($soBezerros);
        $this->assertEqualsWithDelta(2.0, $b['ocupacao']['cabecas_adultas'], 0.001);
    }

    public function test_sem_nenhuma_configuracao_gravada_a_falta_e_categorias_quando_ha_bezerro(): void
    {
        $piquete = $this->piquete($this->fazenda, 'Sem Config');
        $this->povoar($piquete, ['adulto' => 2, 'bezerro' => 1]);

        $lido = $this->piqueteLido($piquete);

        $this->assertNull($lido['ocupacao']['cabecas_adultas']);
        $this->assertNull($lido['ocupacao']['capacidade_hoje']);
        $this->assertSame(['categorias', 'capacidade'], $lido['ocupacao']['faltam'], 'nesta ordem');
    }

    public function test_animal_sem_categoria_fica_a_parte_e_fora_da_conta(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.5, 'conta_jovem' => 0.5]);
        $piquete = $this->piquete($this->fazenda, 'Com Sem Categoria', ['capacidade_media' => 30]);
        $this->povoar($piquete, ['adulto' => 3, 'sem_categoria' => 2]);

        $ocupacao = $this->piqueteLido($piquete)['ocupacao'];

        $this->assertSame(2, $ocupacao['por_categoria']['sem_categoria']);
        $this->assertEqualsWithDelta(3.0, $ocupacao['cabecas_adultas'], 0.001);
    }

    public function test_so_animal_ativo_conta_na_ocupacao(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $piquete = $this->piquete($this->fazenda, 'Com Vendido', ['capacidade_media' => 30]);
        $this->povoar($piquete, ['adulto' => 5]);
        $vendidos = $this->povoar($piquete, ['adulto' => 2]);
        $this->sairDaFazenda($vendidos, '2026-12-01');

        $ocupacao = $this->piqueteLido($piquete)['ocupacao'];

        $this->assertSame(5, $ocupacao['por_categoria']['adulto']);
        $this->assertEqualsWithDelta(5.0, $ocupacao['cabecas_adultas'], 0.001);
    }

    public function test_piquete_sem_capacidade_cadastrada_tem_a_capacidade_nula_e_a_falta_capacidade(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $piquete = $this->piquete($this->fazenda, 'Sem Capacidade');
        $this->povoar($piquete, ['adulto' => 4]);

        $lido = $this->piqueteLido($piquete);

        $this->assertNull($lido['ocupacao']['capacidade_hoje']);
        $this->assertContains('capacidade', $lido['ocupacao']['faltam']);
        $this->assertFalse($lido['ocupacao']['acima']);
        $this->assertEqualsWithDelta(4.0, $lido['ocupacao']['cabecas_adultas'], 0.001);
    }

    public function test_a_capacidade_de_hoje_vem_das_aguas_ou_da_seca_pelo_mes(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8, 9]]);
        $piquete = $this->piquete($this->fazenda, 'Duas Estações', ['capacidade_aguas' => 60, 'capacidade_seca' => 30]);
        $this->povoar($piquete, ['adulto' => 40]);

        $nasAguas = $this->piqueteLido($piquete)['ocupacao'];
        $this->assertSame(60, $nasAguas['capacidade_hoje'], 'dezembro_esta_nas_aguas');
        $this->assertFalse($nasAguas['acima']);

        Carbon::setTestNow('2026-07-15 10:00:00');
        $naSeca = $this->piqueteLido($piquete)['ocupacao'];
        $this->assertSame(30, $naSeca['capacidade_hoje'], 'julho_esta_na_seca');
        $this->assertTrue($naSeca['acima']);

        $this->configurar($this->fazenda, ['meses_seca' => [10, 11, 12]]);
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->assertSame(30, $this->piqueteLido($piquete)['ocupacao']['capacidade_hoje'], 'com_os_meses_trocados_dezembro_e_seca');
    }

    public function test_com_a_media_do_ano_o_mes_nao_muda_a_capacidade(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $piquete = $this->piquete($this->fazenda, 'Média', ['capacidade_media' => 44]);

        $this->assertSame(44, $this->piqueteLido($piquete)['ocupacao']['capacidade_hoje']);
        Carbon::setTestNow('2026-08-01 10:00:00');
        $this->assertSame(44, $this->piqueteLido($piquete)['ocupacao']['capacidade_hoje']);
    }

    public function test_o_lote_dividido_aparece_em_cada_piquete_com_a_parte_e_o_total_do_lote(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $um = $this->piquete($this->fazenda, 'Lado Um', ['capacidade_media' => 50]);
        $dois = $this->piquete($this->fazenda, 'Lado Dois', ['capacidade_media' => 50]);
        $lote = $this->lote($this->fazenda, 'Garrotes Nelore');
        $outroLote = $this->lote($this->fazenda, 'Vacas Paridas');
        $this->povoar($um, ['adulto' => 4], ['lote_id' => $lote]);
        $this->povoar($dois, ['adulto' => 6], ['lote_id' => $lote]);
        $vendido = $this->povoar($dois, ['adulto' => 2], ['lote_id' => $lote]);
        $this->sairDaFazenda($vendido, '2026-12-02');
        $this->povoar($um, ['adulto' => 3], ['lote_id' => $outroLote]);
        $this->povoar($um, ['adulto' => 3]);

        $u = $this->piqueteLido($um)['ocupacao'];
        $d = $this->piqueteLido($dois)['ocupacao'];

        $porLote = collect($u['por_lote'])->keyBy('lote_id');
        $this->assertCount(2, $porLote);
        $this->assertSame(4, $porLote[$lote]['quantidade']);
        $this->assertSame(10, $porLote[$lote]['total_do_lote']);
        $this->assertSame('Garrotes Nelore', $porLote[$lote]['nome']);
        $this->assertSame(3, $porLote[$outroLote]['quantidade']);
        $this->assertSame(3, $porLote[$outroLote]['total_do_lote']);
        $this->assertSame(3, $u['soltos']);
        $this->assertCount(1, $d['por_lote']);
        $this->assertSame(6, $d['por_lote'][0]['quantidade']);
        $this->assertSame(10, $d['por_lote'][0]['total_do_lote']);
        $this->assertSame(0, $d['soltos']);
    }

    public function test_por_categoria_traz_sempre_as_cinco_chaves_com_zero(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.5, 'conta_jovem' => 0.5]);
        $soAdultos = $this->piquete($this->fazenda, 'Só Adultos Cinco', ['capacidade_media' => 25]);
        $vazio = $this->piquete($this->fazenda, 'Vazio Cinco', ['capacidade_media' => 25]);
        $this->povoar($soAdultos, ['adulto' => 6, 'reprodutor' => 1]);

        $cheio = $this->piqueteLido($soAdultos)['ocupacao'];
        $this->assertSame(['adulto' => 6, 'reprodutor' => 1, 'bezerro' => 0, 'jovem' => 0, 'sem_categoria' => 0], $cheio['por_categoria']);
        $this->assertSame(['adulto' => 6, 'reprodutor' => 1, 'bezerro' => 0, 'jovem' => 0, 'sem_categoria' => 0], $cheio['soltos_por_categoria'], 'sem lote, todos são soltos');

        $nenhum = $this->piqueteLido($vazio)['ocupacao'];
        $this->assertSame(['adulto' => 0, 'reprodutor' => 0, 'bezerro' => 0, 'jovem' => 0, 'sem_categoria' => 0], $nenhum['por_categoria']);
        $this->assertSame(0, $nenhum['soltos']);
        $this->assertEqualsWithDelta(0.0, $nenhum['cabecas_adultas'], 0.001);
    }

    public function test_soltos_por_categoria_conta_so_os_animais_sem_lote(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.5, 'conta_jovem' => 0.75]);
        $piquete = $this->piquete($this->fazenda, 'Soltos e Em Lote', ['capacidade_media' => 40]);
        $lote = $this->lote($this->fazenda, 'Bezerros do Desmame');
        $this->povoar($piquete, ['adulto' => 2, 'jovem' => 1, 'sem_categoria' => 1]);
        $this->povoar($piquete, ['bezerro' => 5, 'adulto' => 3], ['lote_id' => $lote]);

        $ocupacao = $this->piqueteLido($piquete)['ocupacao'];

        $this->assertSame(['adulto' => 5, 'reprodutor' => 0, 'bezerro' => 5, 'jovem' => 1, 'sem_categoria' => 1], $ocupacao['por_categoria']);
        $this->assertSame(4, $ocupacao['soltos']);
        $this->assertSame(['adulto' => 2, 'reprodutor' => 0, 'bezerro' => 0, 'jovem' => 1, 'sem_categoria' => 1], $ocupacao['soltos_por_categoria']);
    }

    public function test_por_lote_vem_da_maior_quantidade_para_a_menor_e_no_empate_pelo_id_do_lote(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $piquete = $this->piquete($this->fazenda, 'Vários Lotes', ['capacidade_media' => 80]);
        $pequeno = $this->lote($this->fazenda, 'Lote Pequeno');
        $grande = $this->lote($this->fazenda, 'Lote Grande');
        $empateA = $this->lote($this->fazenda, 'Empate A');
        $empateB = $this->lote($this->fazenda, 'Empate B');
        $this->povoar($piquete, ['adulto' => 2], ['lote_id' => $pequeno]);
        $this->povoar($piquete, ['adulto' => 9], ['lote_id' => $grande]);
        $this->povoar($piquete, ['adulto' => 4], ['lote_id' => $empateB]);
        $this->povoar($piquete, ['adulto' => 4], ['lote_id' => $empateA]);
        $fora = $this->piquete($this->fazenda, 'Outro Piquete');
        $this->povoar($fora, ['adulto' => 5], ['lote_id' => $grande]);

        $porLote = $this->piqueteLido($piquete)['ocupacao']['por_lote'];

        $this->assertSame([$grande, $empateA, $empateB, $pequeno], array_column($porLote, 'lote_id'));
        $this->assertSame([9, 4, 4, 2], array_column($porLote, 'quantidade'));
        $this->assertSame(14, $porLote[0]['total_do_lote'], 'o total do lote conta os ativos de todos os piquetes');
    }

    public function test_falta_informar_do_cadastro_vem_separado_das_faltas_da_lotacao(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.5]);
        $semConta = $this->piquete($this->fazenda, 'Cadastro Completo', ['capacidade_media' => 18]);
        $semNumero = $this->piquete($this->fazenda, 'Sem Número da Capacidade');
        $this->povoar($semConta, ['jovem' => 2]);
        $this->povoar($semNumero, ['adulto' => 3]);

        $a = $this->piqueteLido($semConta);
        $this->assertSame(['categorias'], $a['ocupacao']['faltam']);
        $this->assertNotContains('categorias', $a['falta_informar'], 'a conta é da fazenda, não do cadastro do piquete');
        $this->assertNotContains('capacidade', $a['falta_informar']);

        $b = $this->piqueteLido($semNumero);
        $this->assertSame(['capacidade'], $b['ocupacao']['faltam']);
        $this->assertContains('capacidade', $b['falta_informar']);
        $this->assertArrayNotHasKey('faltam', $b, 'o faltam fica dentro da ocupação');
    }

    public function test_cada_piquete_traz_os_proprios_numeros(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.25, 'conta_jovem' => 1]);
        $a = $this->piquete($this->fazenda, 'Numero A', ['capacidade_media' => 8]);
        $b = $this->piquete($this->fazenda, 'Numero B', ['capacidade_media' => 100]);
        $c = $this->piquete($this->fazenda, 'Numero C');
        $this->povoar($a, ['adulto' => 9, 'bezerro' => 4]);
        $this->povoar($b, ['jovem' => 12, 'reprodutor' => 2]);

        $this->assertEqualsWithDelta(10.0, $this->piqueteLido($a)['ocupacao']['cabecas_adultas'], 0.001);
        $this->assertTrue($this->piqueteLido($a)['ocupacao']['acima']);
        $this->assertEqualsWithDelta(14.0, $this->piqueteLido($b)['ocupacao']['cabecas_adultas'], 0.001);
        $this->assertFalse($this->piqueteLido($b)['ocupacao']['acima']);
        $this->assertEqualsWithDelta(0.0, $this->piqueteLido($c)['ocupacao']['cabecas_adultas'], 0.001);
        $this->assertSame([], $this->piqueteLido($c)['ocupacao']['por_lote']);
    }
}
