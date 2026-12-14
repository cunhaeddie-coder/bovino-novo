<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * E4, DA10 e DA12: as rotas do lote e a leitura. Quantidade, soma e média do
 * lote são lidas dos animais ativos, nunca de coluna do lote.
 */
class LoteHttpTest extends TestCase
{
    use PreparaLote;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    /** @var int[] custos 1850, 3420, 2710, 990 */
    private array $animais;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Sítio Primavera', 'ana@x.com', true);
        $this->animais = array_map(fn (float $c) => $this->animalSemLote($this->fazenda, $c, ['sexo' => 'macho', 'raca' => 'Nelore'])->id, [1850.00, 3420.00, 2710.00, 990.00]);
    }

    private function criar(array $ids, string $nome = 'Garrotes Nelore — pasto do córrego', string $chave = 'criar-1')
    {
        return $this->como($this->token)->postJson('/api/lotes', [
            'fazenda_id' => $this->fazenda, 'nome' => $nome, 'animal_ids' => $ids, 'chave_idempotencia' => $chave,
        ]);
    }

    private function acao(mixed $lote, string $acao, array $corpo, string $chave)
    {
        return $this->como($this->token)->postJson("/api/lotes/{$lote}/{$acao}", array_merge(['fazenda_id' => $this->fazenda, 'chave_idempotencia' => $chave], $corpo));
    }

    public function test_o_lote_diz_quantos_tem_custo_estimado_ou_pendente_e_a_media_nao_conta_o_pendente(): void
    {
        $nascido = ['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'nascido_na_fazenda'];
        $estimado = $this->animalSemLote($this->fazenda, 1730.00, $nascido + ['custo_e_estimativa' => true])->id;
        $pendente = $this->animalSemLote($this->fazenda, 0.00, $nascido)->id;
        $pendente2 = $this->animalSemLote($this->fazenda, 0.00, $nascido)->id;

        $r = $this->criar([$this->animais[0], $estimado, $pendente, $pendente2], 'Misto', 'misto-1')->assertCreated();
        $r->assertJsonPath('lote.qtd_animais', 4)->assertJsonPath('lote.custo_total', '3580.00')
            ->assertJsonPath('lote.custo_estimados', 1)->assertJsonPath('lote.custo_pendentes', 2)
            ->assertJsonPath('lote.custo_medio', '1790.00');
        $id = $r->json('lote.id');

        $lido = collect($this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk()->json('lotes'))->keyBy('id')[$id];
        $this->assertSame([1, 2, '1790.00'], [$lido['custo_estimados'], $lido['custo_pendentes'], $lido['custo_medio']]);
        $this->como($this->token)->getJson("/api/lotes/{$id}?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('lote.custo_estimados', 1)->assertJsonPath('lote.custo_pendentes', 2);

        $solto = $this->animalSemLote($this->fazenda, 0.00, $nascido)->id;
        $this->criar([$solto], 'So pendente', 'misto-2')->assertCreated()
            ->assertJsonPath('lote.custo_total', '0.00')->assertJsonPath('lote.custo_pendentes', 1)->assertJsonPath('lote.custo_medio', null);
    }

    public function test_criar_lote_responde_201_com_quantidade_soma_e_media(): void
    {
        $r = $this->criar([$this->animais[0], $this->animais[1]])->assertCreated();

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('lote.nome', 'Garrotes Nelore — pasto do córrego');
        $r->assertJsonPath('lote.qtd_animais', 2);
        $r->assertJsonPath('lote.custo_total', '5270.00');
        $r->assertJsonPath('lote.custo_medio', '2635.00');
        $r->assertJsonPath('lote.desfeito_em', null);
    }

    public function test_reenvio_da_criacao_devolve_o_mesmo_lote(): void
    {
        $primeiro = $this->criar([$this->animais[0]])->assertCreated();
        $reenvio = $this->criar([$this->animais[0]]);

        $reenvio->assertJsonPath('reenvio_detectado', true);
        $reenvio->assertJsonPath('lote.id', $primeiro->json('lote.id'));
        $this->assertSame(1, DB::table('lotes')->count());
    }

    public function test_criar_valida_nome_animais_e_chave(): void
    {
        $this->criar([$this->animais[0]], '')->assertStatus(422);
        $this->criar([$this->animais[0]], str_repeat('a', 81))->assertStatus(422);
        $this->criar([])->assertStatus(422);
        $this->como($this->token)->postJson('/api/lotes', ['fazenda_id' => $this->fazenda, 'nome' => 'Lote', 'animal_ids' => [$this->animais[0]]])->assertStatus(422);

        $this->assertSame(0, DB::table('lotes')->count());
    }

    public function test_animal_em_lote_ou_vendido_e_recusado_com_422_e_sem_efeito(): void
    {
        $this->criar([$this->animais[0]])->assertCreated();
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 3000.00, '2026-12-05 10:00:00', 'venda-1');

        $this->criar([$this->animais[1], $this->animais[0]], 'Outro', 'criar-2')->assertStatus(422);
        $this->criar([$this->animais[1], $this->animais[2]], 'Outro', 'criar-3')->assertStatus(422);

        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertNull(DB::table('animais')->where('id', $this->animais[1])->value('lote_id'));
    }

    public function test_colocar_tirar_e_desfazer_pelas_rotas(): void
    {
        $lote = $this->criar([$this->animais[0]])->json('lote.id');

        $colocar = $this->acao($lote, 'colocar', ['animal_ids' => [$this->animais[1], $this->animais[2]]], 'colocar-1')->assertOk();
        $colocar->assertJsonPath('lote.qtd_animais', 3);
        $colocar->assertJsonPath('lote.custo_total', '7980.00');
        $colocar->assertJsonPath('lote.custo_medio', '2660.00');

        $tirar = $this->acao($lote, 'tirar', ['animal_ids' => [$this->animais[2]]], 'tirar-1')->assertOk();
        $tirar->assertJsonPath('lote.qtd_animais', 2);
        $tirar->assertJsonPath('lote.custo_total', '5270.00');

        $desfazer = $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk();
        $this->assertNotNull($desfazer->json('lote.desfeito_em'));
        $this->assertSame(0, DB::table('animais')->where('lote_id', $lote)->count());
    }

    public function test_reenvio_de_colocar_tirar_e_desfazer(): void
    {
        $lote = $this->criar([$this->animais[0]])->json('lote.id');

        foreach ([['colocar', [$this->animais[1]]], ['tirar', [$this->animais[1]]]] as [$acao, $ids]) {
            $this->acao($lote, $acao, ['animal_ids' => $ids], "{$acao}-1")->assertOk()->assertJsonPath('reenvio_detectado', false);
            $this->acao($lote, $acao, ['animal_ids' => $ids], "{$acao}-1")->assertOk()->assertJsonPath('reenvio_detectado', true);
        }
        $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk()->assertJsonPath('reenvio_detectado', false);
        $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(4, DB::table('lote_historico')->where('lote_id', $lote)->count());
    }

    public function test_lote_desfeito_recusa_colocar_e_tirar(): void
    {
        $lote = $this->criar([$this->animais[0]])->json('lote.id');
        $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk();

        $this->acao($lote, 'colocar', ['animal_ids' => [$this->animais[1]]], 'colocar-1')->assertStatus(422);
        $this->acao($lote, 'tirar', ['animal_ids' => [$this->animais[0]]], 'tirar-1')->assertStatus(422);
    }

    public function test_lista_traz_quantidade_soma_e_media_lidas_dos_animais_ativos(): void
    {
        $um = $this->criar([$this->animais[0], $this->animais[1], $this->animais[2]], 'Garrotes', 'criar-1')->json('lote.id');
        $dois = $this->criar([$this->animais[3]], 'Bezerros', 'criar-2')->json('lote.id');
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 3000.00, '2026-12-05 10:00:00', 'venda-1');

        $r = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk();

        $lotes = collect($r->json('lotes'))->keyBy('id');
        $this->assertSame('Garrotes', $lotes[$um]['nome']);
        $this->assertSame(2, $lotes[$um]['qtd_animais'], 'o_vendido_nao_conta');
        $this->assertSame('5270.00', $lotes[$um]['custo_total']);
        $this->assertSame('2635.00', $lotes[$um]['custo_medio']);
        $this->assertNull($lotes[$um]['desfeito_em']);
        $this->assertSame(1, $lotes[$dois]['qtd_animais']);
        $this->assertSame('990.00', $lotes[$dois]['custo_total']);
        $this->assertSame('990.00', $lotes[$dois]['custo_medio']);
    }

    public function test_lote_sem_animal_ativo_tem_quantidade_zero_total_zero_e_media_nula(): void
    {
        $lote = $this->criar([$this->animais[0]])->json('lote.id');
        $this->acao($lote, 'tirar', ['animal_ids' => [$this->animais[0]]], 'tirar-1')->assertOk()
            ->assertJsonPath('lote.qtd_animais', 0)
            ->assertJsonPath('lote.custo_total', '0.00')
            ->assertJsonPath('lote.custo_medio', null);

        $lista = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk();
        $leitura = $this->como($this->token)->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([0, '0.00', null], [$lista->json('lotes.0.qtd_animais'), $lista->json('lotes.0.custo_total'), $lista->json('lotes.0.custo_medio')]);
        $this->assertSame([0, '0.00', null], [$leitura->json('lote.qtd_animais'), $leitura->json('lote.custo_total'), $leitura->json('lote.custo_medio')]);
    }

    public function test_lista_esconde_lote_desfeito_a_menos_que_peca(): void
    {
        $vivo = $this->criar([$this->animais[0]], 'Vivo', 'criar-1')->json('lote.id');
        $morto = $this->criar([$this->animais[1]], 'Desfeito', 'criar-2')->json('lote.id');
        $this->acao($morto, 'desfazer', [], 'desfazer-1')->assertOk();

        $padrao = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk();
        $todos = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}&incluir_desfeitos=1")->assertOk();

        $this->assertSame([$vivo], array_column($padrao->json('lotes'), 'id'));
        $this->assertEqualsCanonicalizing([$vivo, $morto], array_column($todos->json('lotes'), 'id'));
    }

    public function test_leitura_do_lote_traz_animais_os_que_sairam_e_o_historico(): void
    {
        $lote = $this->criar([$this->animais[0], $this->animais[1], $this->animais[2]], 'Garrotes', 'criar-1')->json('lote.id');
        $this->acao($lote, 'tirar', ['animal_ids' => [$this->animais[1]]], 'tirar-1')->assertOk();
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 3000.00, '2026-12-05 10:00:00', 'venda-1');

        $r = $this->como($this->token)->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->assertOk();

        $r->assertJsonPath('lote.nome', 'Garrotes');
        $r->assertJsonPath('lote.qtd_animais', 1);
        $r->assertJsonPath('lote.custo_total', '1850.00');
        $r->assertJsonPath('lote.desfeito_em', null);
        $animais = $r->json('lote.animais');
        $this->assertSame([$this->animais[0]], array_column($animais, 'id'));
        $this->assertSame('1850.00', $animais[0]['custo_aquisicao']);
        $this->assertSame('macho', $animais[0]['sexo']);
        $this->assertSame('Nelore', $animais[0]['raca']);
        $this->assertArrayHasKey('categoria', $animais[0]);
        $this->assertArrayHasKey('tipo_origem', $animais[0]);

        $sairam = $r->json('lote.sairam_do_rebanho');
        $this->assertSame([$this->animais[2]], array_column($sairam, 'id'));
        $this->assertSame('vendido', $sairam[0]['status']);
        $this->assertSame('2026-12-05', $sairam[0]['data_saida']);

        $historico = $r->json('lote.historico');
        $this->assertSame(['retirados', 'criado'], array_column($historico, 'tipo'), 'do_mais_novo_para_o_mais_antigo');
        $this->assertSame([$this->animais[1]], $historico[0]['animal_ids']);
        $this->assertSame([$this->animais[0], $this->animais[1], $this->animais[2]], $historico[1]['animal_ids']);
        $this->assertSame('Dono Sítio Primavera', $historico[0]['usuario']);
        $this->assertNotNull($historico[0]['em']);
    }

    public function test_lote_desfeito_e_lido_com_o_historico_de_quem_estava(): void
    {
        $lote = $this->criar([$this->animais[0], $this->animais[1]])->json('lote.id');
        $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk();

        $r = $this->como($this->token)->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertNotNull($r->json('lote.desfeito_em'));
        $this->assertSame([], $r->json('lote.animais'));
        $this->assertSame('desfeito', $r->json('lote.historico.0.tipo'));
        $this->assertEqualsCanonicalizing([$this->animais[0], $this->animais[1]], $r->json('lote.historico.0.animal_ids'));
    }

    public function test_lista_de_animais_traz_o_lote_com_id_e_nome(): void
    {
        $lote = $this->criar([$this->animais[0]], 'Garrotes Nelore', 'criar-1')->json('lote.id');

        $r = $this->como($this->token)->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();

        $porId = collect($r->json('animais'))->keyBy('id');
        $this->assertSame(['id' => $lote, 'nome' => 'Garrotes Nelore'], $porId[$this->animais[0]]['lote']);
        $this->assertNull($porId[$this->animais[1]]['lote']);
        $this->assertEqualsWithDelta(1850.00, (float) Animal::find($this->animais[0])->custo_aquisicao, 0.001);
    }

    public function test_lista_de_animais_apos_desfazer_mostra_animal_sem_lote(): void
    {
        $lote = $this->criar([$this->animais[0]], 'Garrotes Nelore', 'criar-1')->json('lote.id');
        $this->acao($lote, 'desfazer', [], 'desfazer-1')->assertOk();

        $r = $this->como($this->token)->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertNull(collect($r->json('animais'))->firstWhere('id', $this->animais[0])['lote']);
    }
}
