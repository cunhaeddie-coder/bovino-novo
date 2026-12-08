<?php

namespace Tests\Feature\VerticalPastagem;

use App\Models\Funcionario;
use App\Services\FolhaPagamentoService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CongelaNaNoiteDeBrasilia;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * Os avisos da Pastagem (DAp8, contrato fechado em 04/12/2026): hora_de_tirar,
 * acima_da_capacidade, disponivel e sem_piquete, nesta ordem e, dentro do
 * tipo, pelo nome do piquete. GET /api/pastagem/avisos?fazenda_id= e o mesmo
 * bloco no GET /api/painel (DAp2), depois dos dois da CL01. Hoje fixo em
 * 10/12/2026 (dezembro).
 */
class AvisosDaPastagemTest extends TestCase
{
    use CongelaNaNoiteDeBrasilia;
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    private int $outraFazenda;

    private string $outroToken;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Fazenda Santa Rita', 'rita@santarita.com');
        [$this->outraFazenda, , $this->outroToken] = $this->fazendaComDono('Sítio Água Fria', 'agua@fria.com');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Os avisos da rota do Manejo, na ordem em que vêm. */
    private function avisos(?int $fazenda = null): array
    {
        return $this->como($this->token)->getJson('/api/pastagem/avisos?fazenda_id='.($fazenda ?? $this->fazenda))->assertOk()->json('avisos');
    }

    private function avisosDoTipo(string $tipo): array
    {
        return array_values(array_filter($this->avisos(), fn ($a) => $a['tipo'] === $tipo));
    }

    /** Animais adultos e completos (para não entrarem em "dados a completar" do Painel). */
    private function gado(int $piquete, int $quantidade, array $extra = []): array
    {
        return $this->animaisEm($this->fazenda, $piquete, $quantidade, $extra + ['sexo' => 'femea', 'categoria' => 'adulto']);
    }

    /** Põe `quantidade` animais no piquete na data (movimento de entrada). */
    private function entrar(int $piquete, int $quantidade, string $data, array $extra = []): array
    {
        $animais = $this->animaisEm($this->fazenda, null, $quantidade, $extra + ['sexo' => 'femea', 'categoria' => 'adulto']);
        $this->mover($this->fazenda, $this->dono, $data, $piquete, $animais);

        return $animais;
    }

    /** Põe o gado no piquete em `entrada` e tira em `saida` (vai para o `destino`). */
    private function usarETirar(int $piquete, int $destino, string $entrada, string $saida, int $quantidade = 2): void
    {
        $animais = $this->entrar($piquete, $quantidade, $entrada);
        $this->mover($this->fazenda, $this->dono, $saida, $destino, $animais, $piquete);
    }

    public function test_hora_de_tirar_leva_os_dias_em_uso_o_prazo_e_o_gado_por_lote(): void
    {
        $acude = $this->piquete($this->fazenda, 'Açude', ['dias_uso' => 7]);
        $cerca = $this->piquete($this->fazenda, 'Cerca Velha', ['dias_uso' => 5]);
        $garrotes = $this->lote($this->fazenda, 'Garrotes');
        // O lote tem 80 animais: 50 no Açude (há 9 dias) e 30 soltos.
        $this->entrar($acude, 50, '2026-12-01', ['lote_id' => $garrotes]);
        $this->animaisEm($this->fazenda, null, 30, ['lote_id' => $garrotes, 'sexo' => 'femea', 'categoria' => 'adulto']);
        $this->entrar($cerca, 3, '2026-11-20'); // 20 dias, prazo 5, sem lote

        $avisos = $this->avisosDoTipo('hora_de_tirar');

        $this->assertCount(2, $avisos);
        $this->assertSame(['tipo', 'piquete_id', 'nome', 'dias_em_uso', 'dias_uso', 'por_lote'], array_keys($avisos[0]));
        $this->assertSame('hora_de_tirar', $avisos[0]['tipo']);
        $this->assertSame($acude, $avisos[0]['piquete_id']);
        $this->assertSame('Açude', $avisos[0]['nome']);
        $this->assertSame(9, $avisos[0]['dias_em_uso']);
        $this->assertSame(7, $avisos[0]['dias_uso']);
        $this->assertSame([['lote_id' => $garrotes, 'nome' => 'Garrotes', 'quantidade' => 50, 'total_do_lote' => 80]], $avisos[0]['por_lote']);
        $this->assertSame($cerca, $avisos[1]['piquete_id']);
        $this->assertSame(20, $avisos[1]['dias_em_uso']);
        $this->assertSame(5, $avisos[1]['dias_uso']);
        $this->assertSame([], $avisos[1]['por_lote']);
    }

    public function test_hora_de_tirar_so_com_prazo_de_uso_e_os_dias_maiores_que_ele(): void
    {
        $igual = $this->piquete($this->fazenda, 'Dias Iguais', ['dias_uso' => 9]);
        $dentro = $this->piquete($this->fazenda, 'Dentro do Prazo', ['dias_uso' => 15]);
        $semPrazo = $this->piquete($this->fazenda, 'Sem Prazo de Uso');
        $passou = $this->piquete($this->fazenda, 'Passou Um Dia', ['dias_uso' => 8]);
        $this->entrar($igual, 2, '2026-12-01'); // 9 dias, prazo 9: ainda não passou
        $this->entrar($dentro, 2, '2026-12-01'); // 9 dias, prazo 15
        $this->entrar($semPrazo, 2, '2026-10-01'); // 70 dias, sem prazo
        $this->entrar($passou, 2, '2026-12-01'); // 9 dias, prazo 8

        $avisos = $this->avisosDoTipo('hora_de_tirar');

        $this->assertCount(1, $avisos);
        $this->assertSame($passou, $avisos[0]['piquete_id']);
        $this->assertSame(9, $avisos[0]['dias_em_uso']);
        $this->assertSame(8, $avisos[0]['dias_uso']);
    }

    public function test_acima_da_capacidade_leva_a_lotacao_e_a_capacidade_de_hoje(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.50, 'conta_jovem' => 0.75]);
        $grota = $this->piquete($this->fazenda, 'Grota', ['capacidade_media' => 40]);
        $lagoa = $this->piquete($this->fazenda, 'Lagoa', ['capacidade_media' => 30]);
        $igual = $this->piquete($this->fazenda, 'Capacidade Cheia', ['capacidade_media' => 25]);
        $this->gado($grota, 40);
        $this->gado($grota, 6, ['categoria' => 'bezerro']); // 40 + 3 = 43
        $this->gado($lagoa, 30);
        $this->gado($lagoa, 4, ['categoria' => 'jovem']); // 30 + 3 = 33
        $this->gado($igual, 25); // no limite: não passa

        $avisos = $this->avisosDoTipo('acima_da_capacidade');

        $this->assertCount(2, $avisos);
        $this->assertSame(['tipo', 'piquete_id', 'nome', 'cabecas_adultas', 'capacidade_hoje'], array_keys($avisos[0]));
        $this->assertSame($grota, $avisos[0]['piquete_id']);
        $this->assertSame('Grota', $avisos[0]['nome']);
        $this->assertEqualsWithDelta(43.0, $avisos[0]['cabecas_adultas'], 0.001);
        $this->assertSame(40, $avisos[0]['capacidade_hoje']);
        $this->assertSame($lagoa, $avisos[1]['piquete_id']);
        $this->assertEqualsWithDelta(33.0, $avisos[1]['cabecas_adultas'], 0.001);
        $this->assertSame(30, $avisos[1]['capacidade_hoje']);
    }

    public function test_a_capacidade_de_hoje_pela_estacao_vale_para_o_aviso(): void
    {
        // Dezembro é águas (seca em jun-ago): a capacidade das águas manda, não a da seca.
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'aguas_seca', 'meses_seca' => [6, 7, 8]]);
        $piquete = $this->piquete($this->fazenda, 'Estação', ['capacidade_aguas' => 12, 'capacidade_seca' => 30]);
        $this->gado($piquete, 15);

        $avisos = $this->avisosDoTipo('acima_da_capacidade');

        $this->assertCount(1, $avisos);
        $this->assertSame(12, $avisos[0]['capacidade_hoje']);
        $this->assertEqualsWithDelta(15.0, $avisos[0]['cabecas_adultas'], 0.001);
    }

    public function test_sem_capacidade_ou_sem_a_conta_configurada_nao_ha_aviso_de_lotacao(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano', 'conta_bezerro' => 0.40]); // sem conta_jovem
        $semCapacidade = $this->piquete($this->fazenda, 'Sem Capacidade');
        $semConta = $this->piquete($this->fazenda, 'Sem Conta do Jovem', ['capacidade_media' => 5]);
        $this->gado($semCapacidade, 60);
        $this->gado($semConta, 10);
        $this->gado($semConta, 2, ['categoria' => 'jovem']);

        $this->assertSame([], $this->avisosDoTipo('acima_da_capacidade'));
    }

    public function test_disponivel_leva_os_dias_vazio_e_o_prazo_so_de_quem_ja_recebeu_gado_e_tem_prazo(): void
    {
        $para = $this->piquete($this->fazenda, 'Destino Comum');
        $brejo = $this->piquete($this->fazenda, 'Brejo', ['dias_descanso' => 25]);
        $morro = $this->piquete($this->fazenda, 'Morro', ['dias_descanso' => 10]);
        $recente = $this->piquete($this->fazenda, 'Descansando', ['dias_descanso' => 25]); // 5 dias vazio: em descanso
        $semPrazo = $this->piquete($this->fazenda, 'Descansou Sem Prazo'); // recebeu gado, sem prazo
        $virgem = $this->piquete($this->fazenda, 'Nunca Usado', ['dias_descanso' => 20]); // disponível, mas nunca recebeu
        $this->usarETirar($brejo, $para, '2026-10-20', '2026-11-10'); // vazio há 30 dias
        $this->usarETirar($morro, $para, '2026-10-20', '2026-11-30'); // vazio há 10 dias: no prazo
        $this->usarETirar($recente, $para, '2026-10-20', '2026-12-05');
        $this->usarETirar($semPrazo, $para, '2026-10-20', '2026-10-25');

        $avisos = $this->avisosDoTipo('disponivel');

        $this->assertCount(2, $avisos);
        $this->assertSame(['tipo', 'piquete_id', 'nome', 'dias_vazio', 'dias_descanso'], array_keys($avisos[0]));
        $this->assertSame($brejo, $avisos[0]['piquete_id']);
        $this->assertSame('Brejo', $avisos[0]['nome']);
        $this->assertSame(30, $avisos[0]['dias_vazio']);
        $this->assertSame(25, $avisos[0]['dias_descanso']);
        $this->assertSame($morro, $avisos[1]['piquete_id']);
        $this->assertSame(10, $avisos[1]['dias_vazio']);
        $this->assertSame(10, $avisos[1]['dias_descanso']);
        $this->assertNotContains($virgem, array_column($avisos, 'piquete_id'));
    }

    public function test_sem_piquete_conta_os_animais_ativos_so_com_piquete_na_fazenda(): void
    {
        $this->piquete($this->fazenda, 'Único Pasto');
        $this->animaisEm($this->fazenda, null, 7);
        $this->animaisEm($this->fazenda, null, 2, ['status' => 'vendido', 'data_saida' => '2026-12-01']); // inativos não contam
        $this->animaisEm($this->outraFazenda, null, 5); // de outra fazenda

        $avisos = $this->avisosDoTipo('sem_piquete');

        $this->assertSame([['tipo' => 'sem_piquete', 'quantidade' => 7]], $avisos);
        $this->assertArrayNotHasKey('piquete_id', $avisos[0]);
    }

    public function test_sem_piquete_nao_aparece_sem_piquete_na_fazenda_ou_so_com_arquivado_ou_sem_animal(): void
    {
        // A fazenda sem nenhum piquete, com 9 animais soltos.
        $this->animaisEm($this->fazenda, null, 9);
        $this->assertSame([], $this->avisos());

        // Só com piquete arquivado: continua sem aviso.
        $this->piquete($this->fazenda, 'Velho', ['arquivado_em' => now()]);
        $this->assertSame([], $this->avisos());

        // Com piquete ativo mas nenhum animal solto: sem aviso (quantidade zero).
        [$limpa, $donoLimpa, $tokenLimpa] = $this->fazendaComDono('Fazenda Limpa', 'limpa@fazenda.com');
        $p = $this->piquete($limpa, 'Pasto Limpo');
        $this->mover($limpa, $donoLimpa, '2026-12-08', $p, $this->animaisEm($limpa, null, 3));
        $r = $this->como($tokenLimpa)->getJson("/api/pastagem/avisos?fazenda_id={$limpa}")->assertOk();
        $this->assertSame([], $r->json('avisos'));
    }

    public function test_piquete_arquivado_nao_da_aviso_nenhum(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $para = $this->piquete($this->fazenda, 'Pasto Ativo');
        $arquivadoCheio = $this->piquete($this->fazenda, 'Arquivado Cheio', ['dias_uso' => 3, 'capacidade_media' => 4, 'arquivado_em' => now()]);
        $arquivadoVazio = $this->piquete($this->fazenda, 'Arquivado Descansado', ['dias_descanso' => 5, 'arquivado_em' => now()]);
        $this->entrar($arquivadoCheio, 10, '2026-11-01');
        $this->usarETirar($arquivadoVazio, $para, '2026-10-01', '2026-11-01');

        $avisos = $this->avisos();

        $this->assertNotContains($arquivadoCheio, array_column($avisos, 'piquete_id'));
        $this->assertNotContains($arquivadoVazio, array_column($avisos, 'piquete_id'));
        $this->assertSame([], $avisos);
    }

    public function test_piquete_com_situacao_a_mao_nao_da_hora_de_tirar_nem_disponivel_mas_da_lotacao(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $para = $this->piquete($this->fazenda, 'Pasto de Passagem');
        $reforma = $this->piquete($this->fazenda, 'Em Reforma', ['dias_uso' => 4, 'capacidade_media' => 8, 'situacao_manual' => 'reforma', 'situacao_manual_desde' => '2026-12-01']);
        $vedado = $this->piquete($this->fazenda, 'Vedado Descansado', ['dias_descanso' => 6, 'situacao_manual' => 'vedado', 'situacao_manual_desde' => '2026-11-15']);
        $this->entrar($reforma, 11, '2026-11-20'); // 20 dias em uso, prazo 4; 11 de 8
        $this->usarETirar($vedado, $para, '2026-10-01', '2026-11-10'); // 30 dias vazio, prazo 6

        $avisos = $this->avisos();

        $this->assertSame([], $this->avisosDoTipo('hora_de_tirar'));
        $this->assertSame([], $this->avisosDoTipo('disponivel'));
        $lotacao = $this->avisosDoTipo('acima_da_capacidade');
        $this->assertCount(1, $lotacao);
        $this->assertSame($reforma, $lotacao[0]['piquete_id']);
        $this->assertEqualsWithDelta(11.0, $lotacao[0]['cabecas_adultas'], 0.001);
        $this->assertSame(8, $lotacao[0]['capacidade_hoje']);
        $this->assertCount(1, $avisos);
    }

    public function test_a_ordem_e_pelo_tipo_e_dentro_do_tipo_pelo_nome_do_piquete(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $para = $this->piquete($this->fazenda, 'Destino');
        $zeta = $this->piquete($this->fazenda, 'Zeta', ['dias_uso' => 2, 'capacidade_media' => 3]);
        $alfa = $this->piquete($this->fazenda, 'Alfa', ['dias_uso' => 6, 'capacidade_media' => 2]);
        $meio = $this->piquete($this->fazenda, 'Meio', ['dias_descanso' => 10]);
        $fim = $this->piquete($this->fazenda, 'Beta', ['dias_descanso' => 12]);
        $this->entrar($zeta, 5, '2026-12-02'); // 8 dias > 2; 5 > 3
        $this->entrar($alfa, 4, '2026-12-01'); // 9 dias > 6; 4 > 2
        $this->usarETirar($meio, $para, '2026-10-01', '2026-11-20'); // 20 dias vazio
        $this->usarETirar($fim, $para, '2026-10-01', '2026-11-25'); // 15 dias vazio
        $this->animaisEm($this->fazenda, null, 6);

        $avisos = $this->avisos();

        $this->assertSame(
            ['hora_de_tirar:Alfa', 'hora_de_tirar:Zeta', 'acima_da_capacidade:Alfa', 'acima_da_capacidade:Zeta', 'disponivel:Beta', 'disponivel:Meio', 'sem_piquete:'],
            array_map(fn ($a) => $a['tipo'].':'.($a['nome'] ?? ''), $avisos)
        );
        $this->assertSame(['tipo' => 'sem_piquete', 'quantidade' => 6], end($avisos));
    }

    public function test_avisos_de_outra_fazenda_sao_recusados_e_sem_login_e_401(): void
    {
        $this->piquete($this->outraFazenda, 'Pasto de Fora');

        $this->como($this->token)->getJson("/api/pastagem/avisos?fazenda_id={$this->outraFazenda}")->assertStatus(422);
        $this->como($this->token)->getJson('/api/pastagem/avisos')->assertStatus(422);
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', '')->getJson("/api/pastagem/avisos?fazenda_id={$this->fazenda}")->assertStatus(401);
    }

    // ---- O bloco no GET /api/painel (DAp2) ----

    /** Cria contas pendentes na fazenda (folha de pagamento) e devolve os ids das formas de pagamento. */
    private function contasPendentes(int $quantidade, string $mes): array
    {
        for ($i = 1; $i <= $quantidade; $i++) {
            Funcionario::create([
                'fazenda_id' => $this->fazenda, 'nome' => "Peão {$mes}-{$i}", 'salario' => 2000 + $i * 100, 'status' => 'ativo',
                'data_contratacao' => '2026-01-01 08:00:00', 'chave_idempotencia' => "func-avisos-{$mes}-{$i}",
            ]);
        }
        app(FolhaPagamentoService::class)->gerarMes($this->dono, $this->fazenda, $mes);

        return DB::table('formas_pagamento')
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->where('obrigacoes_financeiras.fazenda_id', $this->fazenda)->whereNull('formas_pagamento.pago_em')
            ->orderBy('formas_pagamento.id')->pluck('formas_pagamento.id')->all();
    }

    private function painel(?string $token = null, ?int $fazenda = null)
    {
        return $this->como($token ?? $this->token)->getJson('/api/painel?fazenda_id='.($fazenda ?? $this->fazenda));
    }

    public function test_o_painel_traz_os_avisos_da_pastagem_depois_dos_dois_da_cl01_na_mesma_ordem(): void
    {
        $this->configurar($this->fazenda, ['capacidade_estacao' => 'media_ano']);
        $para = $this->piquete($this->fazenda, 'Destino');
        $acude = $this->piquete($this->fazenda, 'Açude', ['dias_uso' => 7, 'capacidade_media' => 3]);
        $brejo = $this->piquete($this->fazenda, 'Brejo', ['dias_descanso' => 25]);
        $garrotes = $this->lote($this->fazenda, 'Garrotes');
        $this->entrar($acude, 4, '2026-12-01', ['lote_id' => $garrotes]); // 9 dias > 7; 4 > 3
        $this->usarETirar($brejo, $para, '2026-10-20', '2026-11-10'); // 30 dias vazio
        $this->animaisEm($this->fazenda, null, 5, ['sexo' => 'femea', 'categoria' => 'adulto']); // sem piquete
        // Dados a completar: 2 animais no Destino (a sexar e sem categoria).
        $this->gado($para, 1, ['sexo' => 'a_sexar']);
        $this->gado($para, 1, ['categoria' => null]);
        $formas = $this->contasPendentes(3, '2026-09');
        DB::table('formas_pagamento')->whereIn('id', $formas)->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->addDay()->toDateString()]);
        DB::table('formas_pagamento')->where('id', $formas[0])->update(['vencimento' => HojeDaFazenda::de($this->fazenda)->dia()->subDay()->toDateString()]);

        $avisos = $this->painel()->assertOk()->json('avisos');

        $this->assertSame(['dados_a_completar', 'contas_pendentes', 'hora_de_tirar', 'acima_da_capacidade', 'disponivel', 'sem_piquete'], array_column($avisos, 'tipo'));
        $this->assertSame(['tipo' => 'dados_a_completar', 'quantidade' => 2], $avisos[0]);
        $this->assertSame(['tipo' => 'contas_pendentes', 'quantidade' => 3, 'vencidas' => 1], $avisos[1]);
        // Os da pastagem são os mesmos da rota do Manejo, com os mesmos campos.
        $this->assertSame($this->avisos(), array_slice($avisos, 2));
        $this->assertSame(['tipo' => 'hora_de_tirar', 'piquete_id' => $acude, 'nome' => 'Açude', 'dias_em_uso' => 9, 'dias_uso' => 7,
            'por_lote' => [['lote_id' => $garrotes, 'nome' => 'Garrotes', 'quantidade' => 4, 'total_do_lote' => 4]]], $avisos[2]);
        $this->assertSame('acima_da_capacidade', $avisos[3]['tipo']);
        $this->assertSame($acude, $avisos[3]['piquete_id']);
        $this->assertEqualsWithDelta(4.0, $avisos[3]['cabecas_adultas'], 0.001);
        $this->assertSame(3, $avisos[3]['capacidade_hoje']);
        $this->assertSame(['tipo' => 'disponivel', 'piquete_id' => $brejo, 'nome' => 'Brejo', 'dias_vazio' => 30, 'dias_descanso' => 25], $avisos[4]);
        $this->assertSame(['tipo' => 'sem_piquete', 'quantidade' => 5], $avisos[5]);
    }

    public function test_o_painel_so_com_pastagem_nao_traz_os_dois_da_cl01_e_os_numeros_acompanham_a_fazenda(): void
    {
        // Fazenda Santa Rita: um aviso de pasto, nenhum dado a completar nem conta.
        $piquete = $this->piquete($this->fazenda, 'Pasto Um', ['dias_uso' => 3]);
        $this->entrar($piquete, 2, '2026-12-04'); // 6 dias > 3

        // Outra fazenda: 8 animais soltos e um piquete.
        $this->piquete($this->outraFazenda, 'Pasto Dois');
        $this->animaisEm($this->outraFazenda, null, 8, ['sexo' => 'femea', 'categoria' => 'adulto']);

        $minha = $this->painel()->assertOk()->json('avisos');
        $dela = $this->painel($this->outroToken, $this->outraFazenda)->assertOk()->json('avisos');

        $this->assertSame(['hora_de_tirar'], array_column($minha, 'tipo'));
        $this->assertSame(6, $minha[0]['dias_em_uso']);
        $this->assertSame(3, $minha[0]['dias_uso']);
        $this->assertSame([['tipo' => 'sem_piquete', 'quantidade' => 8]], $dela);
    }

    public function test_o_painel_sem_nada_de_pastagem_continua_so_com_os_da_cl01(): void
    {
        $this->animaisEm($this->fazenda, null, 2, ['sexo' => 'a_sexar', 'categoria' => 'adulto']);

        $this->assertSame([['tipo' => 'dados_a_completar', 'quantidade' => 2]], $this->painel()->assertOk()->json('avisos'));
    }
}
