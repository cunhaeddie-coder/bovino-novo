<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\ConfiguracaoFazendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * VP3 = A (15/12/2026), DCV2 (VP3 = A) e DCV12 a DCV14: o Marketplace recusa o animal com o custo pendente ao publicar e na
 * confirmação do vendedor (a primeira ou a segunda). A confirmação do comprador nunca recusa por causa do custo: se for a
 * segunda, a venda fecha marcada "custo pendente" (CV2), e o comprador não vê o custo (A3). Tudo por HTTP.
 */
class MarketplaceRecusaCustoPendenteTest extends TestCase
{
    use RefreshDatabase;

    private const ANUNCIAR_F1 = 'O garrote nº %d está com o custo pendente. Informe o valor de desmama nas Configurações antes de anunciar.';

    private const ANUNCIAR_F2 = 'O garrote nº %d está com o custo pendente. Use o valor de desmama das Configurações antes de anunciar.';

    private const VENDER_F1 = 'O garrote nº %d está com o custo pendente. Informe o valor de desmama nas Configurações antes de vender.';

    private const VENDER_F2 = 'O garrote nº %d está com o custo pendente. Use o valor de desmama das Configurações antes de vender.';

    private int $vendedora;

    private int $compradora;

    private int $outra;

    private int $joao;

    private string $tokenVendedor;

    private string $tokenComprador;

    protected function setUp(): void
    {
        parent::setUp();
        // As vendas daqui têm data fixa: o hoje do teste é o da mais nova (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->vendedora = $this->fazenda('Fazenda Boa Vista');
        $this->compradora = $this->fazenda('Sítio Três Irmãos');
        $this->outra = $this->fazenda('Fazenda Rio Claro');
        $joao = app(AuthService::class)->registrar('João', 'joao@x.com', null, 'senha123');
        $maria = app(AuthService::class)->registrar('Maria', 'maria@x.com', null, 'senha123');
        $this->joao = $joao->id;
        Papel::create(['usuario_id' => $joao->id, 'fazenda_id' => $this->vendedora, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $maria->id, 'fazenda_id' => $this->compradora, 'papel' => 'dono']);
        $this->tokenVendedor = Usuario::findOrFail($joao->id)->createToken('t')->plainTextToken;
        $this->tokenComprador = Usuario::findOrFail($maria->id)->createToken('t')->plainTextToken;
    }

    private function fazenda(string $nome): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
    }

    private function como(string $token): self
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function vendedor(): self
    {
        return $this->como($this->tokenVendedor);
    }

    private function comprador(): self
    {
        return $this->como($this->tokenComprador);
    }

    private function nascido(string $categoria, string $sexo, float $custo = 0.00, bool $estimativa = false, ?int $fazenda = null): Animal
    {
        return Animal::create([
            'fazenda_id' => $fazenda ?? $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'tipo_origem' => 'nascido_na_fazenda', 'categoria' => $categoria, 'sexo' => $sexo, 'custo_e_estimativa' => $estimativa,
        ]);
    }

    private function comprado(float $custo): Animal
    {
        return Animal::create([
            'fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'tipo_origem' => 'comprado', 'categoria' => 'boi', 'sexo' => 'macho',
        ]);
    }

    private function valoresDeDesmama(?float $macho, ?float $femea): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->joao, $this->vendedora, [
            'valor_desmama_macho' => $macho, 'valor_desmama_femea' => $femea,
        ], 'cfg-'.uniqid());
    }

    /** @param  list<int>  $ids */
    private function publicar(array $ids, float $preco, string $chave)
    {
        return $this->vendedor()->postJson('/api/anuncios', [
            'fazenda_id' => $this->vendedora, 'preco_total' => $preco, 'animal_ids' => $ids, 'chave_idempotencia' => $chave,
        ]);
    }

    /** O anúncio de antes deste item: gravado direto, sem passar pela recusa de publicar. */
    private function anuncioAntigo(array $animais, float $preco): Anuncio
    {
        $anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => $preco, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach(array_map(fn (Animal $a) => $a->id, $animais));

        return $anuncio;
    }

    /** Propõe e aceita, por HTTP; devolve o id da negociação (status aceita). */
    private function aceita(Anuncio $anuncio, float $preco, string $chave): int
    {
        $id = $this->comprador()->postJson('/api/negociacoes', [
            'anuncio_id' => $anuncio->id, 'fazenda_compradora_id' => $this->compradora, 'preco_proposto' => $preco, 'chave_idempotencia' => $chave,
        ])->assertSuccessful()->json('negociacao.id');
        $this->vendedor()->postJson("/api/negociacoes/{$id}/aceitar")->assertOk();

        return $id;
    }

    private function confirmarVendedor(int $negociacaoId)
    {
        return $this->vendedor()->postJson("/api/negociacoes/{$negociacaoId}/confirmar-vendedor");
    }

    private function confirmarComprador(int $negociacaoId)
    {
        return $this->comprador()->postJson("/api/negociacoes/{$negociacaoId}/confirmar-comprador");
    }

    /** @return array<string, mixed> */
    private function retrato(): array
    {
        $r = [];
        foreach (['anuncios', 'anuncio_animal', 'negociacoes', 'vendas', 'compras', 'venda_animal', 'obrigacoes_financeiras', 'lancamentos_fiscais'] as $t) {
            $r[$t] = DB::getSchemaBuilder()->hasTable($t) ? DB::table($t)->count() : null;
        }
        $r['eventos'] = DB::table('eventos_dominio')->count();
        $r['animais'] = DB::table('animais')->orderBy('id')->get(['id', 'status', 'fazenda_id', 'custo_aquisicao', 'custo_e_estimativa'])->map(fn ($a) => (array) $a)->all();

        return $r;
    }

    // ---- Publicar (DCV12, DCV13) ----

    public function test_publicar_o_garrote_pendente_sem_o_valor_do_macho_pede_o_valor_e_nao_grava_nada(): void
    {
        $garrote = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $this->publicar([$garrote->id], 4120.00, 'anun-f1')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::ANUNCIAR_F1, $garrote->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame(0, Anuncio::count());
        $this->assertSame(0, DB::table('anuncio_animal')->count());
    }

    public function test_publicar_o_garrote_pendente_com_o_valor_do_macho_manda_usar_o_valor(): void
    {
        $this->valoresDeDesmama(2140.00, null);
        $garrote = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $this->publicar([$garrote->id], 4230.00, 'anun-f2')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::ANUNCIAR_F2, $garrote->id));

        $this->assertSame($antes, $this->retrato());
    }

    public function test_publicar_um_comprado_e_dois_pendentes_cita_o_de_menor_id(): void
    {
        $this->valoresDeDesmama(2140.00, null);
        $comprado = $this->comprado(2615.00);
        $novilha = $this->nascido('jovem', 'femea');
        $garrote = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $r = $this->publicar([$garrote->id, $comprado->id, $novilha->id], 7340.00, 'anun-dois')->assertStatus(422);

        $this->assertSame("A novilha nº {$novilha->id} está com o custo pendente. Informe o valor de desmama nas Configurações antes de anunciar.", $r->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_publicam_sem_recusa_o_bezerro_o_estimado_o_comprado_o_do_rebanho_existente_e_o_garrote_com_o_valor_usado(): void
    {
        $this->valoresDeDesmama(2140.00, 1985.00);
        $bezerro = $this->nascido('bezerro', 'macho');
        $estimado = $this->nascido('jovem', 'macho', 1865.00, true);
        $comprado = $this->comprado(2615.00);
        $existente = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 1745.00, 'status' => 'ativo', 'categoria' => 'adulto', 'sexo' => 'femea']);
        $garrote = $this->nascido('jovem', 'macho');

        $this->vendedor()->postJson('/api/desmamas/usar-valor', [
            'fazenda_id' => $this->vendedora, 'animal_ids' => [$garrote->id], 'chave_idempotencia' => 'usar-anun',
        ])->assertSuccessful();

        $this->publicar([$bezerro->id], 1110.00, 'anun-bez')->assertCreated();
        $this->publicar([$estimado->id], 2220.00, 'anun-est')->assertCreated();
        $this->publicar([$comprado->id], 3330.00, 'anun-comp')->assertCreated();
        $this->publicar([$existente->id], 4440.00, 'anun-exist')->assertCreated();
        $this->publicar([$garrote->id], 5550.00, 'anun-usado')->assertCreated();
        $this->assertSame(5, Anuncio::count());
    }

    public function test_publicar_o_pendente_de_outra_fazenda_recebe_a_recusa_de_sempre(): void
    {
        $alheio = $this->nascido('jovem', 'macho', 0.00, false, $this->outra);
        $antes = $this->retrato();

        $r = $this->publicar([$alheio->id], 3870.00, 'anun-alheio')->assertStatus(422);

        $this->assertStringContainsString('Anúncio só aceita animais ativos da própria Fazenda', $r->json('mensagem'));
        $this->assertStringNotContainsString('custo pendente', $r->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
    }

    // ---- Confirmação do vendedor (DCV14) ----

    public function test_vendedor_confirma_primeiro_com_o_pendente_recebe_a_frase_da_venda_e_nada_grava(): void
    {
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$garrote], 5160.00);
        $negociacao = $this->aceita($anuncio, 4975.00, 'neg-vf1');
        $antes = $this->retrato();

        $this->confirmarVendedor($negociacao)->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::VENDER_F1, $garrote->id));

        $fresca = Negociacao::findOrFail($negociacao);
        $this->assertSame('aceita', $fresca->status);
        $this->assertNull($fresca->confirmado_vendedor_em);
        $this->assertNull($fresca->confirmado_vendedor_por);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_vendedor_confirma_primeiro_com_o_pendente_e_o_valor_do_macho_recebe_a_frase_de_usar_o_valor(): void
    {
        $this->valoresDeDesmama(2140.00, null);
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$garrote], 5260.00);
        $negociacao = $this->aceita($anuncio, 5015.00, 'neg-vf2');
        $antes = $this->retrato();

        $this->confirmarVendedor($negociacao)->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::VENDER_F2, $garrote->id));

        $this->assertNull(Negociacao::findOrFail($negociacao)->confirmado_vendedor_em);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_bezerro_publicado_pela_rota_e_desmamado_depois_sem_o_valor_e_recusado_na_confirmacao(): void
    {
        $bezerro = $this->nascido('bezerro', 'macho');
        $anuncioId = $this->publicar([$bezerro->id], 3190.00, 'anun-bez-desm')->assertCreated()->json('anuncio.id');
        $negociacao = $this->aceita(Anuncio::findOrFail($anuncioId), 3055.00, 'neg-desm');
        $bezerro->update(['categoria' => 'jovem']);

        $this->confirmarVendedor($negociacao)->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::VENDER_F1, $bezerro->id));

        $this->assertNull(Negociacao::findOrFail($negociacao)->confirmado_vendedor_em);
    }

    public function test_vendedor_confirma_por_ultimo_com_o_pendente_recebe_a_frase_e_nada_se_grava(): void
    {
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$garrote], 5360.00);
        $negociacao = $this->aceita($anuncio, 5075.00, 'neg-ultimo');
        $this->confirmarComprador($negociacao)->assertOk();
        $antes = $this->retrato();

        $this->confirmarVendedor($negociacao)->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::VENDER_F1, $garrote->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame(0, Venda::count());
        $this->assertSame(0, DB::table('venda_animal')->count());
        $this->assertSame(0, DB::table('compras')->count());
        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'negociacao_concluida')->count());
        $fresca = Negociacao::findOrFail($negociacao);
        $this->assertSame('aceita', $fresca->status);
        $this->assertNotNull($fresca->confirmado_comprador_em);
        $this->assertNull($fresca->confirmado_vendedor_em);
        $this->assertSame('ativo', $anuncio->fresh()->status);
        $this->assertSame('ativo', $garrote->fresh()->status);
    }

    public function test_vendedor_por_ultimo_com_um_animal_ja_vendido_e_outro_pendente_cancela_sem_a_frase_do_custo(): void
    {
        $comprado = $this->comprado(2615.00);
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$comprado, $garrote], 6240.00);
        $negociacao = $this->aceita($anuncio, 6010.00, 'neg-409');
        $this->confirmarComprador($negociacao)->assertOk();
        $this->vendedor()->postJson('/api/vendas', [
            'fazenda_id' => $this->vendedora, 'animal_ids' => [$comprado->id], 'valor_bruto' => 3105.00,
            'data_venda' => '2026-12-10', 'chave_idempotencia' => 'venda-409',
        ])->assertCreated();

        $r = $this->confirmarVendedor($negociacao)->assertStatus(409);

        $this->assertStringContainsString('os animais saíram do rebanho do vendedor', $r->json('mensagem'));
        $this->assertStringNotContainsString('custo pendente', $r->json('mensagem'));
        $this->assertSame('cancelada', Negociacao::findOrFail($negociacao)->status);
    }

    public function test_vendedor_primeiro_com_um_animal_fora_do_rebanho_e_outro_pendente_grava_sem_a_frase(): void
    {
        $comprado = $this->comprado(2615.00);
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$comprado, $garrote], 6340.00);
        $negociacao = $this->aceita($anuncio, 6110.00, 'neg-fora');
        $this->vendedor()->postJson('/api/vendas', [
            'fazenda_id' => $this->vendedora, 'animal_ids' => [$comprado->id], 'valor_bruto' => 3205.00,
            'data_venda' => '2026-12-10', 'chave_idempotencia' => 'venda-fora',
        ])->assertCreated();

        $this->confirmarVendedor($negociacao)->assertOk();

        $this->assertNotNull(Negociacao::findOrFail($negociacao)->confirmado_vendedor_em);
    }

    public function test_reenvio_da_confirmacao_do_vendedor_devolve_a_negociacao_sem_a_frase(): void
    {
        $bezerro = $this->nascido('bezerro', 'macho');
        $anuncioId = $this->publicar([$bezerro->id], 3290.00, 'anun-reenvio')->assertCreated()->json('anuncio.id');
        $negociacao = $this->aceita(Anuncio::findOrFail($anuncioId), 3115.00, 'neg-reenvio');
        $this->confirmarVendedor($negociacao)->assertOk();
        $bezerro->update(['categoria' => 'jovem']);

        $this->confirmarVendedor($negociacao)->assertOk()->assertJsonPath('negociacao.status', 'aceita');
    }

    // ---- Confirmação do comprador (DCV2: nunca recusa por causa do custo) ----

    public function test_comprador_por_ultimo_com_o_pendente_fecha_a_venda_marcada_e_nao_ve_o_custo(): void
    {
        $bezerro = $this->nascido('bezerro', 'macho');
        $anuncioId = $this->publicar([$bezerro->id], 3390.00, 'anun-comp-ult')->assertCreated()->json('anuncio.id');
        $negociacao = $this->aceita(Anuncio::findOrFail($anuncioId), 3215.00, 'neg-comp-ult');
        $this->confirmarVendedor($negociacao)->assertOk();
        $bezerro->update(['categoria' => 'jovem']);

        $r = $this->confirmarComprador($negociacao)->assertOk()->assertJsonPath('negociacao.status', 'concluida');

        $vendaId = (int) $r->json('negociacao.venda_id');
        $this->assertSame('0.00', (string) Venda::findOrFail($vendaId)->cpv);
        $this->vendedor()->getJson("/api/vendas/{$vendaId}?fazenda_id={$this->vendedora}")->assertOk()->assertJsonPath('venda.custo_pendentes', 1);

        $this->assertNull($r->json('venda'));
        $this->assertNull($r->json('cpv'));
        $this->assertStringNotContainsStringIgnoringCase('custo', $r->getContent());

        $pedido = $this->comprador()->getJson("/api/vendas/{$vendaId}?fazenda_id={$this->compradora}");
        $this->assertNotSame(200, $pedido->getStatusCode());
        $this->assertStringNotContainsStringIgnoringCase('custo', $pedido->getContent());
    }

    public function test_depois_de_usar_o_valor_o_vendedor_por_ultimo_fecha_com_o_custo_estimado(): void
    {
        $this->valoresDeDesmama(2140.00, 1985.00);
        $garrote = $this->nascido('jovem', 'macho');
        $anuncio = $this->anuncioAntigo([$garrote], 5460.00);
        $negociacao = $this->aceita($anuncio, 5135.00, 'neg-usado');
        $this->confirmarComprador($negociacao)->assertOk();
        $this->vendedor()->postJson('/api/desmamas/usar-valor', [
            'fazenda_id' => $this->vendedora, 'animal_ids' => [$garrote->id], 'chave_idempotencia' => 'usar-neg',
        ])->assertSuccessful();

        $r = $this->confirmarVendedor($negociacao)->assertOk()->assertJsonPath('negociacao.status', 'concluida');

        $vendaId = (int) $r->json('negociacao.venda_id');
        $detalhe = $this->vendedor()->getJson("/api/vendas/{$vendaId}?fazenda_id={$this->vendedora}")->assertOk();
        $detalhe->assertJsonPath('venda.custo_estimados', 1)->assertJsonPath('venda.custo_pendentes', 0);
        $this->assertSame('2140.00', (string) Venda::findOrFail($vendaId)->cpv);
        $item = collect($detalhe->json('venda.animais'))->firstWhere('id', $garrote->id);
        $this->assertTrue($item['custo_e_estimativa']);
        $this->assertSame('2140.00', $item['custo']);
    }
}
