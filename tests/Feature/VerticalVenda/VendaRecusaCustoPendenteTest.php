<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\ConfiguracaoFazendaService;
use App\Services\GtaService;
use App\Services\SeparacaoVendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CV1 = A (14/12/2026), DCV1 a DCV3: um animal com o custo pendente (nascido na fazenda, fora de bezerro, custo 0 e sem
 * estimativa) não sai por venda. A recusa mora no `VendaService::registrarSemAcesso`, por onde passam a Nova venda, o
 * pagamento com animal e a conclusão da GTA e da separação. O Marketplace tem a recusa dele (VP3 = A, 15/12/2026) no
 * `MarketplaceRecusaCustoPendenteTest`: a venda do Marketplace passa por aqui só na confirmação do vendedor.
 */
class VendaRecusaCustoPendenteTest extends TestCase
{
    use RefreshDatabase;

    private const F1 = 'O garrote nº %d está com o custo pendente. Informe o valor de desmama nas Configurações antes de vender.';

    private const F2 = 'O garrote nº %d está com o custo pendente. Use o valor de desmama das Configurações antes de vender.';

    private int $fazendaA;

    private int $fazendaB;

    private int $donoA;

    private string $tokenA;

    protected function setUp(): void
    {
        parent::setUp();
        // As vendas daqui têm data fixa: o hoje do teste é o da mais nova (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->fazendaA = $this->fazenda('Sítio Primavera');
        $this->fazendaB = $this->fazenda('Fazenda Serra Azul');
        $this->donoA = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        $this->tokenA = Usuario::where('email', 'ana@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function fazenda(string $nome): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
    }

    private function ana(): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$this->tokenA}");
    }

    private function animal(int $fazenda, float $custo, array $extra = []): Animal
    {
        return Animal::create(array_merge(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'], $extra));
    }

    private function nascido(string $categoria, string $sexo, float $custo = 0.00, bool $estimativa = false, ?int $fazenda = null): Animal
    {
        return $this->animal($fazenda ?? $this->fazendaA, $custo, [
            'tipo_origem' => 'nascido_na_fazenda', 'categoria' => $categoria, 'sexo' => $sexo, 'custo_e_estimativa' => $estimativa,
        ]);
    }

    private function comprado(float $custo): Animal
    {
        return $this->animal($this->fazendaA, $custo, ['tipo_origem' => 'comprado', 'categoria' => 'boi', 'sexo' => 'macho']);
    }

    private function valoresDeDesmama(?float $macho, ?float $femea): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->donoA, $this->fazendaA, [
            'valor_desmama_macho' => $macho, 'valor_desmama_femea' => $femea,
        ], 'cfg-'.uniqid());
    }

    /** @return array<string, mixed> */
    private function retrato(): array
    {
        $r = [];
        foreach (['vendas', 'obrigacoes_financeiras', 'lancamentos_fiscais', 'venda_animal', 'formas_pagamento', 'lancamentos'] as $t) {
            $r[$t] = DB::getSchemaBuilder()->hasTable($t) ? DB::table($t)->count() : null;
        }
        $r['venda_concluida'] = DB::table('eventos_dominio')->where('tipo', 'venda_concluida')->count();
        $r['eventos'] = DB::table('eventos_dominio')->count();
        $r['animais'] = DB::table('animais')->orderBy('id')->get(['id', 'status', 'data_saida', 'custo_aquisicao', 'custo_e_estimativa'])->map(fn ($a) => (array) $a)->all();

        return $r;
    }

    private function venderPorHttp(array $animais, float $valor, string $chave)
    {
        return $this->ana()->postJson('/api/vendas', [
            'fazenda_id' => $this->fazendaA, 'animal_ids' => array_map(fn ($a) => $a->id, $animais),
            'valor_bruto' => $valor, 'data_venda' => '2026-12-10', 'chave_idempotencia' => $chave,
        ]);
    }

    public function test_venda_do_garrote_pendente_sem_o_valor_do_macho_pede_o_valor_e_nao_grava_nada(): void
    {
        $pendente = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $this->venderPorHttp([$pendente], 4210.00, 'cvp-f1')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F1, $pendente->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame(0, Venda::count());
        $this->assertSame('ativo', $pendente->fresh()->status);
        $this->assertNull($pendente->fresh()->data_saida);
    }

    public function test_venda_do_garrote_pendente_com_o_valor_do_macho_nas_configuracoes_manda_usar_o_valor(): void
    {
        $this->valoresDeDesmama(1950.00, null);
        $pendente = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $this->venderPorHttp([$pendente], 4310.00, 'cvp-f2')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F2, $pendente->id));

        $this->assertSame($antes, $this->retrato());
    }

    public function test_com_o_valor_na_linha_da_raca_dele_a_recusa_manda_usar_o_valor_e_nada_se_grava(): void
    {
        // "Outras raças" sem valor para o macho: só a linha da raça (escrita sem acento e em maiúsculas no animal) tem.
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->donoA, $this->fazendaA, [
            'valor_desmama_femea' => 1760.00,
            'racas' => [['raca' => 'Guzerá', 'valor_macho' => 2385.50, 'valor_femea' => 2015.25]],
        ], 'cfg-raca-com-valor');
        $pendente = $this->nascido('jovem', 'macho');
        $pendente->update(['raca' => 'GUZERA']);
        $antes = $this->retrato();

        $this->venderPorHttp([$pendente], 4415.00, 'cvp-raca-com')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F2, $pendente->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', $pendente->fresh()->status);
    }

    public function test_com_a_linha_da_raca_sem_o_valor_do_sexo_a_recusa_pede_o_valor_mesmo_com_o_de_outras_racas(): void
    {
        app(ConfiguracaoFazendaService::class)->gravarDesmama($this->donoA, $this->fazendaA, [
            'valor_desmama_macho' => 1945.75, 'valor_desmama_femea' => 1765.00,
            'racas' => [['raca' => 'Tabapuã', 'valor_femea' => 2095.40]],
        ], 'cfg-raca-sem-valor');
        $pendente = $this->nascido('jovem', 'macho');
        $pendente->update(['raca' => 'Tabapuã']);
        $antes = $this->retrato();

        $this->venderPorHttp([$pendente], 4525.00, 'cvp-raca-sem')->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F1, $pendente->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', $pendente->fresh()->status);
    }

    public function test_com_um_comprado_e_dois_pendentes_a_frase_cita_o_de_menor_id_e_o_comprado_continua_ativo(): void
    {
        $comprado = $this->comprado(2730.00);
        $novilha = $this->nascido('jovem', 'femea');
        $garrote = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $r = $this->venderPorHttp([$garrote, $comprado, $novilha], 7770.00, 'cvp-dois')->assertStatus(422);

        $this->assertSame("A novilha nº {$novilha->id} está com o custo pendente. Informe o valor de desmama nas Configurações antes de vender.", $r->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
        $this->assertSame('ativo', $comprado->fresh()->status);
    }

    public function test_depois_de_usar_o_valor_das_configuracoes_a_venda_passa_com_o_custo_estimado(): void
    {
        $this->valoresDeDesmama(1950.00, 1780.00);
        $comprado = $this->comprado(2730.00);
        $pendente = $this->nascido('jovem', 'macho');

        $this->ana()->postJson('/api/desmamas/usar-valor', [
            'fazenda_id' => $this->fazendaA, 'animal_ids' => [$pendente->id], 'chave_idempotencia' => 'cvp-usar',
        ])->assertSuccessful();

        $r = $this->venderPorHttp([$comprado, $pendente], 6000.00, 'cvp-passa')->assertCreated();
        $venda = Venda::findOrFail($r->json('venda.id'));

        $this->assertSame('4680.00', (string) $venda->cpv, 'CPV: 1.950,00 do garrote + 2.730,00 do comprado');
        $this->assertSame('1320.00', (string) $venda->receita_liquida);
        $this->assertEquals(1950.00, DB::table('venda_animal')->where('venda_id', $venda->id)->where('animal_id', $pendente->id)->value('custo'));

        $detalhe = $this->ana()->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $detalhe->assertJsonPath('venda.custo_estimados', 1)->assertJsonPath('venda.custo_pendentes', 0);
        $itens = collect($detalhe->json('venda.animais'))->keyBy('id');
        $this->assertTrue($itens[$pendente->id]['custo_e_estimativa']);
        $this->assertSame('1950.00', $itens[$pendente->id]['custo']);
    }

    public function test_nao_recusa_o_bezerro_o_estimado_o_comprado_e_o_do_rebanho_existente(): void
    {
        $bezerro = $this->nascido('bezerro', 'macho');
        $estimado = $this->nascido('jovem', 'macho', 1830.00, true);
        $comprado = $this->comprado(2640.00);
        $existente = $this->animal($this->fazendaA, 0.00, ['categoria' => 'adulto', 'sexo' => 'femea']);

        $this->venderPorHttp([$bezerro, $estimado, $comprado, $existente], 9990.00, 'cvp-livres')->assertCreated();

        foreach ([$bezerro, $estimado, $comprado, $existente] as $a) {
            $this->assertSame('vendido', $a->fresh()->status);
        }
    }

    public function test_pagamento_com_animal_pendente_recusa_a_parcela_continua_pendente_e_nada_se_grava(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
        $compra = Compra::create([
            'fazenda_id' => $this->fazendaA, 'fornecedor_id' => $fornecedor, 'chave_idempotencia' => 'compra-cvp',
            'data_compra' => '2026-01-01', 'valor_total' => 8800,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazendaA, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 8800]);
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => 'dinheiro',
            'valor' => 3350.00, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
        $pendente = $this->nascido('jovem', 'macho');
        $antes = $this->retrato();

        $this->ana()->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $pendente->id])
            ->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F1, $pendente->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertNull($forma->fresh()->liquidada_em ?? null);
        $this->assertSame(0, DB::table('eventos_dominio')->where('tipo', 'forma_pagamento_liquidada')->count());
    }

    public function test_conclusao_da_gta_com_pendente_recusa_e_a_gta_continua_emitida(): void
    {
        $pendente = $this->nascido('jovem', 'macho');
        $gta = app(GtaService::class)->registrar($this->donoA, $this->fazendaA, [$pendente->id], 'Frigorífico Central', 1, 5120.00, '2026-12-01 08:00:00', 'cvp-gta')['gta'];
        $antes = $this->retrato();

        $this->ana()->postJson("/api/gtas/{$gta->id}/concluir", ['fazenda_id' => $this->fazendaA])
            ->assertStatus(422)->assertJsonPath('mensagem', sprintf(self::F1, $pendente->id));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('emitida', $gta->fresh()->status);
        $this->assertNull($gta->fresh()->venda_id);
    }

    public function test_conclusao_da_separacao_com_pendente_recusa_e_a_separacao_continua_aberta(): void
    {
        $pendente = $this->nascido('jovem', 'macho');
        $servico = app(SeparacaoVendaService::class);
        $separacao = $servico->registrar($this->donoA, $this->fazendaA, [$pendente->id], 3980.00, '2026-12-01 08:00:00', 'cvp-sep')['separacao'];
        $antes = $this->retrato();

        try {
            $servico->concluir($this->donoA, $separacao->id);
            $this->fail('a conclusão devia ser recusada');
        } catch (DomainException $e) {
            $this->assertSame(sprintf(self::F1, $pendente->id), $e->getMessage());
        }

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('aberta', $separacao->fresh()->status);
    }

    public function test_pendente_de_outra_fazenda_recebe_a_recusa_de_sempre_nunca_a_frase_do_custo(): void
    {
        $alheio = $this->nascido('jovem', 'macho', 0.00, false, $this->fazendaB);
        $antes = $this->retrato();

        $r = $this->venderPorHttp([$alheio], 4440.00, 'cvp-alheio')->assertStatus(422);

        $this->assertStringContainsString('não pertencem a esta Fazenda', $r->json('mensagem'));
        $this->assertStringNotContainsString('custo pendente', $r->json('mensagem'));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_usar_valor_continua_recusando_o_animal_que_nao_esta_pendente_com_a_frase_de_hoje(): void
    {
        $this->valoresDeDesmama(1950.00, 1780.00);
        $estimado = $this->nascido('jovem', 'macho', 1830.00, true);

        $this->ana()->postJson('/api/desmamas/usar-valor', [
            'fazenda_id' => $this->fazendaA, 'animal_ids' => [$estimado->id], 'chave_idempotencia' => 'cvp-usar-nao',
        ])->assertStatus(422)->assertJsonPath('mensagem', "O garrote nº {$estimado->id} não está com o valor pendente.");
    }
}
