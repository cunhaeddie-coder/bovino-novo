<?php

namespace Tests\Feature\VerticalProtocoloReprodutivo;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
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
 * O desfazer da saída reabre só as etapas que ela fechou (INV-012): aqui, o anular da venda (E4-A1.03, DE10);
 * o desfazer da morte é do pacote 2.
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

    private function vender(Animal $vaca, float $valor): int
    {
        return app(VendaService::class)->registrar($this->jose, $this->fazenda, [$vaca->id], $valor, '2026-12-05 10:00:00', 'venda-'.(++$this->contador).'-'.uniqid())['venda']->id;
    }

    private function morrer(Animal $vaca): int
    {
        return app(MorteService::class)->registrar($this->jose, $this->fazenda, [$vaca->id], 'raio', '2026-12-05 09:00:00', 'morte-'.(++$this->contador).'-'.uniqid())['morte']->id;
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

    public function test_a_etapa_fechada_pela_saida_nao_se_cumpre_depois(): void
    {
        $mimosa = $this->vaca(3110.0);
        $protocolo = $this->protocoloDe($mimosa);
        $this->vender($mimosa, 5230.0);

        $this->assertThrows(
            fn () => app(ProtocoloReprodutivoService::class)->cumprirEtapa($this->jose, $protocolo, 'prostaglandina', '2026-12-04 00:00:00'),
            DomainException::class
        );
        $this->assertNull($this->etapas($protocolo)['prostaglandina']->data_realizada);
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
