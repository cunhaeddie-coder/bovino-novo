<?php

namespace Tests\Feature\VerticalProtocoloReprodutivo;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\Desfazer\DesfazerMorteService;
use App\Services\Desfazer\DesfazerProtocoloReprodutivoService;
use App\Services\MorteService;
use App\Services\ProtocoloReprodutivoService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * E4-A1.04, FD1 (DE7): o protocolo que estava no meio quando o animal saiu. A saída (venda e morte, nesta
 * etapa) fecha as etapas abertas ("não feita: a vaca saiu do rebanho em 05/12/2026": `etapas_protocolo.nao_feita_em`,
 * `saida_tipo` e `saida_id`) e marca o protocolo como interrompido (`protocolos_reprodutivos.interrompido_em`).
 * O desfazer da saída reabre só as etapas que ela fechou (INV-012). A etapa fechada ainda se marca como feita, com a data
 * até o dia da saída que a fechou (QL4 = A, 14/12/2026).
 *
 * O protocolo da vaca Mimosa começa em 01/12/2026 (implante feito no dia); ela é vendida (ou morre) em 05/12/2026.
 * Valores e datas diferentes entre si (R3).
 */
class ProtocoloInterrompidoTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $jose;

    private string $token;

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));

        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'titular_id' => $titular->id])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->jose = $usuario->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vaca(float $custo): Animal
    {
        return Animal::create([
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    private function protocoloDe(Animal $vaca, string $inicio = '2026-12-01'): int
    {
        return app(ProtocoloReprodutivoService::class)->iniciar(
            $this->jose, $this->fazenda, [$vaca->id], "{$inicio} 08:00:00", 'protocolo-'.(++$this->contador).'-'.uniqid()
        )['protocolo']->id;
    }

    private function vender(Animal $vaca, float $valor, string $dia = '2026-12-05'): int
    {
        return app(VendaService::class)->registrar($this->jose, $this->fazenda, [$vaca->id], $valor, "{$dia} 10:00:00", 'venda-'.(++$this->contador).'-'.uniqid())['venda']->id;
    }

    private function morrer(Animal $vaca, string $dia = '2026-12-05'): int
    {
        return app(MorteService::class)->registrar($this->jose, $this->fazenda, [$vaca->id], 'raio', "{$dia} 09:00:00", 'morte-'.(++$this->contador).'-'.uniqid())['morte']->id;
    }

    /** @return array<string, \stdClass> as etapas do protocolo, por tipo */
    private function etapas(int $protocolo): array
    {
        return DB::table('etapas_protocolo')->where('protocolo_reprodutivo_id', $protocolo)->get()->keyBy('tipo')->all();
    }

    /** @return array<string, array{string}> */
    public static function asSaidas(): array
    {
        return ['venda' => ['venda'], 'morte' => ['morte']];
    }

    #[DataProvider('asSaidas')]
    public function test_a_saida_fecha_as_etapas_abertas_e_interrompe_o_protocolo(string $saida): void
    {
        $mimosa = $this->vaca(2875.0);
        $protocolo = $this->protocoloDe($mimosa);
        $implanteAntes = $this->etapas($protocolo)['implante'];

        $saidaId = $saida === 'venda' ? $this->vender($mimosa, 4960.0) : $this->morrer($mimosa);

        $etapas = $this->etapas($protocolo);
        foreach (['prostaglandina', 'retirada_ia'] as $tipo) {
            $this->assertNull($etapas[$tipo]->data_realizada, "{$tipo} continua sem ser feita");
            $this->assertNotNull($etapas[$tipo]->nao_feita_em, "{$tipo} ficou 'não feita'");
            $this->assertSame($saida, $etapas[$tipo]->saida_tipo);
            $this->assertSame($saidaId, (int) $etapas[$tipo]->saida_id);
        }
        // A etapa que já tinha sido feita antes da saída não muda (INV-026).
        $this->assertEquals($implanteAntes->data_realizada, $etapas['implante']->data_realizada);
        $this->assertNull($etapas['implante']->nao_feita_em);
        $this->assertNull($etapas['implante']->saida_tipo);
        $this->assertNull($etapas['implante']->saida_id);

        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
    }

    /**
     * QL4 = A: a vaca começa o protocolo em 01/12, recebe a prostaglandina em 08/12, é vendida em 09/12 e a etapa só é marcada em
     * 11/12. Ela passa a feita; a retirada continua fechada e o protocolo, interrompido.
     */
    public function test_a_etapa_fechada_pela_saida_se_marca_com_a_data_antes_dela(): void
    {
        $mimosa = $this->vaca(3110.0);
        $protocolo = $this->protocoloDe($mimosa);
        $vendaId = $this->vender($mimosa, 5230.0, '2026-12-09');
        $this->travelTo(Carbon::parse('2026-12-11 15:00:00', 'UTC'));

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/protocolos-reprodutivos/{$protocolo}/etapas", ['tipo_etapa' => 'prostaglandina', 'data_realizada' => '2026-12-08'])
            ->assertOk()->assertJsonPath('reenvio_detectado', false);

        $etapas = $this->etapas($protocolo);
        $this->assertSame('2026-12-08', substr((string) $etapas['prostaglandina']->data_realizada, 0, 10));
        $this->assertSame([null, null, null], [$etapas['prostaglandina']->nao_feita_em, $etapas['prostaglandina']->saida_tipo, $etapas['prostaglandina']->saida_id]);
        // A que não foi marcada continua como a saída a deixou.
        $this->assertNull($etapas['retirada_ia']->data_realizada);
        $this->assertSame(['2026-12-09', 'venda', $vendaId], [substr((string) $etapas['retirada_ia']->nao_feita_em, 0, 10), $etapas['retirada_ia']->saida_tipo, (int) $etapas['retirada_ia']->saida_id]);
        $this->assertSame(['em_andamento', '2026-12-09'], $this->situacao($protocolo));

        $lista = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->getJson("/api/protocolos-reprodutivos?fazenda_id={$this->fazenda}")->assertOk()->json('protocolos.0');
        $this->assertSame([null, null, "não feita: a vaca nº {$mimosa->id} saiu do rebanho em 09/12/2026"], array_column($lista['etapas'], 'nao_feita'));
    }

    /** O rastro: a etapa que estava fechada leva no evento o que a saída tinha gravado nela; a aberta, não. */
    #[DataProvider('asSaidas')]
    public function test_o_evento_da_etapa_fechada_guarda_qual_saida_a_tinha_fechado(string $saida): void
    {
        $mimosa = $this->vaca(2995.0);
        $estrela = $this->vaca(3455.0);
        $daMimosa = $this->protocoloDe($mimosa);
        $daEstrela = $this->protocoloDe($estrela, '2026-12-02');
        $saidaId = $saida === 'venda' ? $this->vender($mimosa, 5185.0, '2026-12-07') : $this->morrer($mimosa, '2026-12-07');

        $this->marcar($daMimosa, 'prostaglandina', '2026-12-06');
        $this->marcar($daEstrela, 'prostaglandina', '2026-12-04');

        $fechada = $this->eventoDaEtapa($daMimosa);
        $this->assertSame(['2026-12-07', $saida, $saidaId], [$fechada['nao_feita_em'], $fechada['saida_tipo'], $fechada['saida_id']]);
        foreach (['nao_feita_em', 'saida_tipo', 'saida_id'] as $campo) {
            $this->assertArrayNotHasKey($campo, $this->eventoDaEtapa($daEstrela));
        }
    }

    /** @return array<string, mixed> o payload do evento da prostaglandina cumprida */
    private function eventoDaEtapa(int $protocolo): array
    {
        return json_decode((string) DB::table('eventos_dominio')->where('chave_idempotencia', "protocolo:{$protocolo}:etapa:prostaglandina:evento:evento")->value('payload'), true);
    }

    #[DataProvider('asSaidas')]
    public function test_o_dia_da_saida_vale_e_o_dia_seguinte_nao(string $saida): void
    {
        $mimosa = $this->vaca(2935.0);
        $protocolo = $this->protocoloDe($mimosa);
        $saida === 'venda' ? $this->vender($mimosa, 5110.0) : $this->morrer($mimosa);
        $antes = $this->etapas($protocolo);

        $this->assertSame(
            "A vaca nº {$mimosa->id} saiu do rebanho em 05/12/2026. A data não pode ser depois disso.",
            $this->recusa($protocolo, 'prostaglandina', '2026-12-06')
        );
        $this->assertEquals($antes, $this->etapas($protocolo), 'a recusa não muda nada');
        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'etapa_protocolo_cumprida')->count());

        $this->marcar($protocolo, 'prostaglandina', '2026-12-05');
        $this->assertSame('2026-12-05', substr((string) $this->etapas($protocolo)['prostaglandina']->data_realizada, 0, 10));
    }

    public function test_as_recusas_de_sempre_continuam_na_etapa_fechada(): void
    {
        $mimosa = $this->vaca(3075.0);
        $protocolo = $this->protocoloDe($mimosa, '2026-12-02');
        $this->vender($mimosa, 5340.0);

        $this->assertSame('A data não pode ser depois de hoje.', $this->recusa($protocolo, 'prostaglandina', '2026-12-11'));
        $this->assertSame('A data não pode ser antes do começo do protocolo (02/12/2026).', $this->recusa($protocolo, 'prostaglandina', '2026-12-01'));
        $this->assertNull($this->etapas($protocolo)['prostaglandina']->data_realizada);
    }

    public function test_com_as_tres_feitas_o_protocolo_fica_concluido_e_o_reenvio_nao_repete(): void
    {
        $mimosa = $this->vaca(2615.0);
        $protocolo = $this->protocoloDe($mimosa);
        $vendaId = $this->vender($mimosa, 4555.0);

        $this->marcar($protocolo, 'prostaglandina', '2026-12-03');
        $this->marcar($protocolo, 'retirada_ia', '2026-12-04');
        $this->assertSame(['concluido', null], $this->situacao($protocolo));

        $reenvio = app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo, 'retirada_ia', '2026-12-02');
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame('2026-12-04', substr((string) $this->etapas($protocolo)['retirada_ia']->data_realizada, 0, 10));
        $this->assertSame(2, DB::table('eventos_dominio')->where('tipo', 'etapa_protocolo_cumprida')->count());

        // O desfazer da saída não tem mais o que reabrir, e o concluído fica.
        app(VendaService::class)->anular($this->jose, $vendaId, 'anular-'.uniqid());
        $this->assertSame(['concluido', null], $this->situacao($protocolo));
        $this->assertNotNull($this->etapas($protocolo)['retirada_ia']->data_realizada);
    }

    public function test_anular_a_venda_depois_reabre_so_a_que_continua_fechada(): void
    {
        $mimosa = $this->vaca(3185.0);
        $protocolo = $this->protocoloDe($mimosa);
        $vendaId = $this->vender($mimosa, 5465.0);
        $this->marcar($protocolo, 'prostaglandina', '2026-12-04');

        app(VendaService::class)->anular($this->jose, $vendaId, 'anular-'.uniqid());

        $etapas = $this->etapas($protocolo);
        $this->assertSame('2026-12-04', substr((string) $etapas['prostaglandina']->data_realizada, 0, 10));
        $this->assertNull($etapas['retirada_ia']->data_realizada);
        $this->assertSame([null, null, null], [$etapas['retirada_ia']->nao_feita_em, $etapas['retirada_ia']->saida_tipo, $etapas['retirada_ia']->saida_id]);
        $this->assertSame(['em_andamento', null], $this->situacao($protocolo));
    }

    /**
     * Dois animais que saem por saídas diferentes: a Mimosa é vendida em 05/12 e a Estrela morre em 08/12. Quem fecha é a
     * morte (LC27), e o dia dela é o limite.
     */
    public function test_no_protocolo_de_dois_o_limite_e_o_dia_da_saida_que_fechou(): void
    {
        $mimosa = $this->vaca(2765.0);
        $estrela = $this->vaca(3415.0);
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar(
            $this->jose, $this->fazenda, [$mimosa->id, $estrela->id], '2026-12-01 08:00:00', 'protocolo-'.(++$this->contador).'-'.uniqid()
        )['protocolo']->id;
        $vendaId = $this->vender($mimosa, 4925.0);
        $morteId = $this->morrer($estrela, '2026-12-08');

        $this->assertSame(
            "A vaca nº {$estrela->id} saiu do rebanho em 08/12/2026. A data não pode ser depois disso.",
            $this->recusa($protocolo, 'prostaglandina', '2026-12-09')
        );
        // 07/12: a Mimosa já tinha saído, a Estrela ainda estava.
        $this->marcar($protocolo, 'prostaglandina', '2026-12-07');
        $this->assertSame(['em_andamento', '2026-12-08'], $this->situacao($protocolo));

        // Anular a venda da Mimosa não mexe no que a morte fechou.
        app(VendaService::class)->anular($this->jose, $vendaId, 'anular-'.uniqid());
        $this->assertSame(['morte', $morteId], [$this->etapas($protocolo)['retirada_ia']->saida_tipo, (int) $this->etapas($protocolo)['retirada_ia']->saida_id]);
        $this->assertSame(['em_andamento', '2026-12-08'], $this->situacao($protocolo));

        app(DesfazerMorteService::class)->desfazer($this->jose, $this->fazenda, $morteId, 'desfaz-'.uniqid());
        $etapas = $this->etapas($protocolo);
        $this->assertSame('2026-12-07', substr((string) $etapas['prostaglandina']->data_realizada, 0, 10));
        $this->assertNull($etapas['retirada_ia']->nao_feita_em);
        $this->assertSame(['em_andamento', null], $this->situacao($protocolo));
    }

    public function test_quem_nao_opera_nao_marca_a_etapa_fechada(): void
    {
        $mimosa = $this->vaca(2495.0);
        $protocolo = $this->protocoloDe($mimosa);
        $this->vender($mimosa, 4365.0);
        $vaqueiro = app(AuthService::class)->registrar('Pedro', 'pedro@fazenda.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $vaqueiro, 'fazenda_id' => $this->fazenda, 'papel' => 'vaqueiro']);

        $this->assertThrows(
            fn () => app(ProtocoloReprodutivoService::class)->cumprirEtapa($vaqueiro, $protocolo, 'prostaglandina', '2026-12-04'),
            FazendaNaoEncontrada::class
        );
        $this->assertNull($this->etapas($protocolo)['prostaglandina']->data_realizada);
        $this->assertSame(['em_andamento', '2026-12-05'], $this->situacao($protocolo));
    }

    public function test_o_protocolo_desfeito_nao_marca_a_etapa_fechada(): void
    {
        $mimosa = $this->vaca(2585.0);
        $protocolo = $this->protocoloDe($mimosa);
        $this->vender($mimosa, 4475.0);
        app(DesfazerProtocoloReprodutivoService::class)->desfazer($this->jose, $this->fazenda, $protocolo, 'desfaz-'.uniqid());

        $this->assertSame('Este protocolo já foi desfeito em 10/12/2026.', $this->recusa($protocolo, 'prostaglandina', '2026-12-04'));
        $this->assertNotNull($this->etapas($protocolo)['prostaglandina']->nao_feita_em);
    }

    private function marcar(int $protocolo, string $tipo, string $dia): void
    {
        $this->assertFalse(app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo, $tipo, $dia)['reenvio_detectado']);
    }

    private function recusa(int $protocolo, string $tipo, string $dia): string
    {
        try {
            app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo, $tipo, $dia);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $this->fail("a etapa {$tipo} em {$dia} devia ser recusada");
    }

    /** @return array{string, ?string} o status e o dia da interrupção */
    private function situacao(int $protocolo): array
    {
        $p = DB::table('protocolos_reprodutivos')->where('id', $protocolo)->first();

        return [$p->status, $p->interrompido_em === null ? null : substr((string) $p->interrompido_em, 0, 10)];
    }

    /** A frase do FD1 chega à tela pela lista de protocolos: "não feita: a vaca saiu do rebanho em 05/12/2026". */
    public function test_a_lista_traz_a_frase_da_etapa_nao_feita(): void
    {
        $mimosa = $this->vaca(2690.0);
        $this->protocoloDe($mimosa);
        $this->vender($mimosa, 4415.0);

        $resposta = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->getJson("/api/protocolos-reprodutivos?fazenda_id={$this->fazenda}")->assertOk();

        $texto = json_encode($resposta->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString("não feita: a vaca nº {$mimosa->id} saiu do rebanho em 05/12/2026", $texto);
    }

    public function test_o_protocolo_de_outro_animal_continua_aberto(): void
    {
        $mimosa = $this->vaca(2920.0);
        $estrela = $this->vaca(3380.0);
        $daMimosa = $this->protocoloDe($mimosa);
        $daEstrela = $this->protocoloDe($estrela, '2026-12-02');

        $this->vender($mimosa, 4780.0);

        foreach ($this->etapas($daEstrela) as $etapa) {
            $this->assertNull($etapa->nao_feita_em);
            $this->assertNull($etapa->saida_tipo);
        }
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $daEstrela)->value('interrompido_em'));
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $daMimosa)->value('interrompido_em'));
    }

    public function test_o_protocolo_ja_concluido_nao_e_interrompido_pela_saida(): void
    {
        $mimosa = $this->vaca(2555.0);
        $protocolo = $this->protocoloDe($mimosa);
        $service = app(ProtocoloReprodutivoService::class);
        $service->cumprirEtapa($this->jose, $protocolo, 'prostaglandina', '2026-12-02 00:00:00');
        $service->cumprirEtapa($this->jose, $protocolo, 'retirada_ia', '2026-12-03 00:00:00');

        $this->vender($mimosa, 4690.0);

        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));
        foreach ($this->etapas($protocolo) as $etapa) {
            $this->assertNull($etapa->nao_feita_em);
        }
    }

    /** INV-012: o desfazer da saída reabre só o que ela fechou. Aqui, o anular da venda (DE10). */
    public function test_anular_a_venda_reabre_as_etapas_que_ela_fechou(): void
    {
        $mimosa = $this->vaca(3045.0);
        $protocolo = $this->protocoloDe($mimosa);
        $vendaId = $this->vender($mimosa, 5075.0);

        app(VendaService::class)->anular($this->jose, $vendaId, 'anular-'.uniqid());

        $etapas = $this->etapas($protocolo);
        foreach (['prostaglandina', 'retirada_ia'] as $tipo) {
            $this->assertNull($etapas[$tipo]->nao_feita_em);
            $this->assertNull($etapas[$tipo]->saida_tipo);
            $this->assertNull($etapas[$tipo]->saida_id);
        }
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));

        // A etapa reaberta volta a poder ser feita.
        $resultado = app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo, 'prostaglandina', '2026-12-08 00:00:00');
        $this->assertFalse($resultado['reenvio_detectado']);
    }

    public function test_anular_a_venda_nao_reabre_a_etapa_fechada_por_outra_saida(): void
    {
        $mimosa = $this->vaca(3260.0);
        $estrela = $this->vaca(2410.0);
        $daEstrela = $this->protocoloDe($estrela);
        $vendaDaMimosa = $this->vender($mimosa, 4880.0);
        $this->morrer($estrela);

        app(VendaService::class)->anular($this->jose, $vendaDaMimosa, 'anular-'.uniqid());

        $etapas = $this->etapas($daEstrela);
        $this->assertNotNull($etapas['prostaglandina']->nao_feita_em);
        $this->assertSame('morte', $etapas['prostaglandina']->saida_tipo);
    }

    /**
     * LC20: a correção que devolve um animal reabre só as etapas dele, e as do outro animal da mesma venda continuam
     * fechadas, com o id da raiz da cadeia. A correção só tira animais da venda (nunca põe um), então não há etapa a fechar nela.
     */
    public function test_corrigir_a_venda_reabre_so_as_etapas_do_animal_que_volta(): void
    {
        $mimosa = $this->vaca(2840.0);
        $estrela = $this->vaca(3195.0);
        $daMimosa = $this->protocoloDe($mimosa);
        $daEstrela = $this->protocoloDe($estrela, '2026-12-02');
        $vendaId = app(VendaService::class)->registrar($this->jose, $this->fazenda, [$mimosa->id, $estrela->id], 9120.0, '2026-12-05 10:00:00', 'venda-'.(++$this->contador).'-'.uniqid())['venda']->id;

        $correcao = app(VendaService::class)->corrigir($this->jose, $vendaId, [$estrela->id], 4630.0, 'corrigir-'.uniqid());
        $this->assertFalse($correcao['reenvio_detectado']);

        foreach ($this->etapas($daMimosa) as $tipo => $etapa) {
            $this->assertNull($etapa->nao_feita_em, "{$tipo} da Mimosa reabriu");
            $this->assertNull($etapa->saida_id);
        }
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $daMimosa)->value('interrompido_em'));

        $etapasDaEstrela = $this->etapas($daEstrela);
        $this->assertNotNull($etapasDaEstrela['prostaglandina']->nao_feita_em);
        $this->assertSame('venda', $etapasDaEstrela['prostaglandina']->saida_tipo);
        $this->assertSame($vendaId, (int) $etapasDaEstrela['prostaglandina']->saida_id, 'o id da raiz, e não o da versão');
        $this->assertNotNull(DB::table('protocolos_reprodutivos')->where('id', $daEstrela)->value('interrompido_em'));

        // Anular a versão nova (a atual) reabre o que sobrou, pelo id da raiz.
        app(VendaService::class)->anular($this->jose, $correcao['venda']->id, 'anular-'.uniqid());
        foreach ($this->etapas($daEstrela) as $etapa) {
            $this->assertNull($etapa->nao_feita_em);
        }
    }

    /** LC27: o protocolo com mais de um animal só fecha quando nenhum animal dele continua no rebanho; a saída que tira o último fica gravada. */
    public function test_o_protocolo_de_dois_animais_so_fecha_quando_sai_o_ultimo(): void
    {
        $mimosa = $this->vaca(2710.0);
        $estrela = $this->vaca(3330.0);
        $protocolo = app(ProtocoloReprodutivoService::class)->iniciar(
            $this->jose, $this->fazenda, [$mimosa->id, $estrela->id], '2026-12-01 08:00:00', 'protocolo-'.(++$this->contador).'-'.uniqid()
        )['protocolo']->id;

        $this->vender($mimosa, 4870.0);
        foreach ($this->etapas($protocolo) as $etapa) {
            $this->assertNull($etapa->nao_feita_em, 'a Estrela continua no rebanho: o protocolo segue aberto');
        }
        $this->assertNull(DB::table('protocolos_reprodutivos')->where('id', $protocolo)->value('interrompido_em'));

        $morteId = $this->morrer($estrela);
        $etapas = $this->etapas($protocolo);
        $this->assertSame('morte', $etapas['prostaglandina']->saida_tipo);
        $this->assertSame($morteId, (int) $etapas['prostaglandina']->saida_id);

        $resposta = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->getJson("/api/protocolos-reprodutivos?fazenda_id={$this->fazenda}")->assertOk();
        $this->assertSame(
            "não feita: a vaca nº {$estrela->id} saiu do rebanho em 05/12/2026",
            $resposta->json('protocolos.0.etapas.1.nao_feita'),
            'a frase fala do animal que saiu por último'
        );
        $this->assertNull($resposta->json('protocolos.0.etapas.0.nao_feita'), 'a etapa feita não traz frase');
    }
}
