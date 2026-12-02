<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Models\Anuncio;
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
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\NegociacaoService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * E4, DA10: formar lote não muda o custo. Todo animal tem custo próprio, em
 * lote ou não; a venda usa o custo de cada animal e nunca lê nem muda o lote.
 * Custos DIFERENTES de propósito (1.850,00 e 3.420,00): com valores iguais a
 * média esconde o defeito. A soma do lote é lida dos animais ativos.
 */
class CustoComLoteTest extends TestCase
{
    use PreparaLote;
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    private int $lote;

    private int $barato;

    private int $caro;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->dono, $this->token] = $this->fazendaComDono('Sítio Primavera', 'ana@x.com', true);
        [$this->lote, [$this->barato, $this->caro]] = $this->loteComAnimais($this->fazenda, [1850.00, 3420.00]);
    }

    private function custosGravados(int $vendaId): array
    {
        return DB::table('venda_animal')->where('venda_id', $vendaId)->orderBy('animal_id')
            ->pluck('custo', 'animal_id')->map(fn ($c) => round((float) $c, 2))->all();
    }

    public function test_vender_um_animal_do_lote_tem_cpv_igual_ao_custo_dele(): void
    {
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->barato], 2600.00, '2026-12-05 10:00:00', 'v-um')['venda'];

        $this->assertEqualsWithDelta(1850.00, (float) $venda->cpv, 0.001, 'cpv_e_o_custo_do_animal_nao_a_media_2635');
        $this->assertSame([$this->barato => 1850.00], $this->custosGravados($venda->id));
        $this->assertSame(1, $this->qtdDoLote($this->lote));
        $this->assertEqualsWithDelta(3420.00, $this->somaDoLote($this->lote), 0.001, 'o_lote_que_ficou_soma_o_custo_do_outro');
        $this->assertSame($this->lote, (int) Animal::find($this->barato)->lote_id, 'a_venda_nao_mexe_no_lote_id');
    }

    public function test_vender_o_animal_caro_tem_cpv_do_caro(): void
    {
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->caro], 4000.00, '2026-12-05 10:00:00', 'v-caro')['venda'];

        $this->assertEqualsWithDelta(3420.00, (float) $venda->cpv, 0.001);
        $this->assertEqualsWithDelta(1850.00, $this->somaDoLote($this->lote), 0.001);
    }

    public function test_vender_os_dois_juntos_soma_os_dois_custos(): void
    {
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->barato, $this->caro], 7000.00, '2026-12-05 10:00:00', 'v-dois')['venda'];

        $this->assertEqualsWithDelta(5270.00, (float) $venda->cpv, 0.001);
        $this->assertSame([$this->barato => 1850.00, $this->caro => 3420.00], $this->custosGravados($venda->id));
        $this->assertSame(0, $this->qtdDoLote($this->lote));
    }

    public function test_correcao_que_devolve_um_animal_nao_mexe_em_custo_nem_no_cpv_de_quem_fica(): void
    {
        $vendas = app(VendaService::class);
        $original = $vendas->registrar($this->dono, $this->fazenda, [$this->barato, $this->caro], 7000.00, '2026-12-05 10:00:00', 'v-corrige')['venda'];

        $correcao = $vendas->corrigir($this->dono, $original->id, [$this->caro], 4200.00, 'corr-1')['correcao'];

        $this->assertEqualsWithDelta(3420.00, (float) $correcao->cpv, 0.001, 'cpv_de_quem_ficou_e_o_custo_dele');
        $this->assertSame([$this->caro => 3420.00], $this->custosGravados($correcao->id));
        $devolvido = Animal::find($this->barato);
        $this->assertSame('ativo', $devolvido->status);
        $this->assertEqualsWithDelta(1850.00, (float) $devolvido->custo_aquisicao, 0.001, 'o_custo_do_animal_que_volta_nao_muda');
        $this->assertSame($this->lote, (int) $devolvido->lote_id, 'a_correcao_devolve_o_animal_ao_lote_dele');
        $this->assertSame(1, $this->qtdDoLote($this->lote));
        $this->assertEqualsWithDelta(1850.00, $this->somaDoLote($this->lote), 0.001);
        $this->assertEqualsWithDelta(3420.00, (float) Animal::find($this->caro)->custo_aquisicao, 0.001);
    }

    public function test_morte_de_um_animal_do_lote_nao_toca_o_custo_dos_outros(): void
    {
        app(MorteService::class)->registrar($this->dono, $this->fazenda, [$this->barato], 'doença', '2026-12-05 08:00:00', 'morte-1');

        $this->assertSame('morto', Animal::find($this->barato)->status);
        $this->assertEqualsWithDelta(1850.00, (float) Animal::find($this->barato)->custo_aquisicao, 0.001);
        $this->assertSame($this->lote, (int) Animal::find($this->barato)->lote_id, 'a_morte_nao_mexe_no_lote_id');
        $this->assertEqualsWithDelta(3420.00, (float) Animal::find($this->caro)->custo_aquisicao, 0.001);
        $this->assertSame(1, $this->qtdDoLote($this->lote));
        $this->assertEqualsWithDelta(3420.00, $this->somaDoLote($this->lote), 0.001);
    }

    public function test_pagar_conta_com_animal_de_lote_vende_pelo_custo_do_animal(): void
    {
        $origem = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Marília'])->id,
            'chave_idempotencia' => 'compra-x', 'data_compra' => '2026-01-01', 'valor_total' => 90000,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $origem->id, 'direcao' => 'a_pagar', 'valor' => 90000]);
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => 'dinheiro',
            'valor' => 2750, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);

        $this->como($this->token)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $this->barato])->assertOk();

        $venda = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();
        $this->assertEqualsWithDelta(1850.00, (float) $venda->cpv, 0.001);
        $this->assertSame('vendido', Animal::find($this->barato)->status);
        $this->assertEqualsWithDelta(3420.00, $this->somaDoLote($this->lote), 0.001);
    }

    /** INV-003 com a regra nova: os 4 canais dão as mesmas consequências, e o lote não é lido. */
    public function test_mesma_venda_pelos_4_canais_tem_as_mesmas_consequencias(): void
    {
        $direta = $this->venderPorCanal('direta');

        foreach (['gta', 'separacao', 'marketplace'] as $canal) {
            $this->assertEquals($direta, $this->venderPorCanal($canal), "canal_{$canal}_diverge_da_venda_direta");
        }

        $this->assertSame(1, $direta['qtd_do_lote']);
        $this->assertEqualsWithDelta(2710.00, $direta['soma_do_lote'], 0.001);
        $this->assertEqualsWithDelta(5270.00, $direta['cpv'], 0.001);
        $this->assertSame([1850.00, 3420.00], $direta['custos_gravados']);
        $this->assertSame(['vendido', 'vendido'], $direta['status_vendidos']);
    }

    public function test_detalhe_da_venda_nova_traz_o_custo_de_cada_animal_e_nao_diz_media_do_lote(): void
    {
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->barato, $this->caro], 7000.00, '2026-12-05 10:00:00', 'v-detalhe')['venda'];

        $r = $this->como($this->token)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([$this->barato, $this->caro], array_column($r->json('venda.animais'), 'id'));
        $this->assertSame(['1850.00', '3420.00'], array_column($r->json('venda.animais'), 'custo'));
        $this->assertSame([false, false], array_column($r->json('venda.animais'), 'custo_e_media_do_lote'));
        $r->assertJsonPath('venda.cpv', '5270.00');
    }

    /** @return array<string, mixed> */
    private function venderPorCanal(string $canal): array
    {
        [$fazenda, $usuario] = $this->fazendaComDono("Fazenda {$canal}", "{$canal}@x.com", true);
        [$lote, $animais] = $this->loteComAnimais($fazenda, [1850.00, 3420.00, 2710.00]);
        $vendidos = [$animais[0], $animais[1]];

        $vendaId = match ($canal) {
            'direta' => app(VendaService::class)->registrar($usuario, $fazenda, $vendidos, 6000.00, '2026-12-05 10:00:00', 'venda')['venda']->id,
            'gta' => $this->concluirGta($usuario, $fazenda, $vendidos),
            'separacao' => $this->concluirSeparacao($usuario, $fazenda, $vendidos),
            'marketplace' => $this->venderNoMarketplace($usuario, $fazenda, $vendidos),
        };

        $venda = Venda::findOrFail($vendaId);

        return [
            'qtd_do_lote' => $this->qtdDoLote($lote),
            'soma_do_lote' => $this->somaDoLote($lote),
            'cpv' => round((float) $venda->cpv, 2),
            'deducao_fiscal' => round((float) $venda->deducao_fiscal, 2),
            'receita_liquida' => round((float) $venda->receita_liquida, 2),
            'a_receber' => round((float) ObrigacaoFinanceira::where('venda_id', $venda->id)->sole()->valor, 2),
            'custos_gravados' => array_values($this->custosGravados($venda->id)),
            'status_vendidos' => Animal::whereIn('id', $vendidos)->orderBy('id')->pluck('status')->all(),
        ];
    }

    private function concluirGta(int $usuario, int $fazenda, array $animais): int
    {
        $gtas = app(GtaService::class);
        $gta = $gtas->registrar($usuario, $fazenda, $animais, 'Frigorífico Central', 2, 6000.00, '2026-12-05 08:00:00', 'gta')['gta'];

        return $gtas->concluir($usuario, $gta->id)['venda']->id;
    }

    private function concluirSeparacao(int $usuario, int $fazenda, array $animais): int
    {
        $separacoes = app(SeparacaoVendaService::class);
        $separacao = $separacoes->registrar($usuario, $fazenda, $animais, 6000.00, '2026-12-05 08:00:00', 'separacao')['separacao'];

        return $separacoes->concluir($usuario, $separacao->id)['venda']->id;
    }

    private function venderNoMarketplace(int $vendedor, int $fazenda, array $animais): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $compradora = Usuario::create(['nome' => 'Maria'])->id;
        $fazendaCompradora = Fazenda::create(['nome' => 'Sítio Comprador', 'estado' => 'MT', 'titular_id' => $titular->id])->id;
        Papel::create(['usuario_id' => $compradora, 'fazenda_id' => $fazendaCompradora, 'papel' => 'dono']);

        $anuncio = Anuncio::create(['fazenda_id' => $fazenda, 'preco_total' => 6000, 'status' => 'ativo', 'publicado_em' => '2026-12-01']);
        $anuncio->animais()->attach($animais);

        $negociacoes = app(NegociacaoService::class);
        $negociacao = $negociacoes->propor($compradora, $anuncio->id, $fazendaCompradora, 6000, 'proposta')['negociacao'];
        $negociacoes->aceitar($vendedor, $negociacao->id);
        $negociacoes->confirmarComprador($compradora, $negociacao->id);

        return $negociacoes->confirmarVendedor($vendedor, $negociacao->id)['venda']->id;
    }
}
