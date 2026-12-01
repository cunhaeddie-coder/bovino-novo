<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\CompraService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Achado A1 (conferência de 30/11/2026), DA2: a venda grava o custo de cada
 * animal (venda_animal.custo) e a correção usa esses custos, nunca a média da
 * venda. Os testes usam custos DIFERENTES de propósito: com valores iguais a
 * média e o custo do animal coincidem e o defeito fica escondido.
 */
class CustoPorAnimalTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $jose;

    private VendaService $vendas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendas = app(VendaService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    private function custosGravados(int $vendaId): array
    {
        return DB::table('venda_animal')->where('venda_id', $vendaId)->orderBy('animal_id')
            ->pluck('custo', 'animal_id')
            ->map(fn ($c) => round((float) $c, 2))
            ->all();
    }

    public function test_correcao_usa_o_custo_do_animal_que_ficou(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
        $compra = app(CompraService::class)->registrar($this->jose, $this->fazenda, $fornecedor, [1000.00, 3000.00], '2026-01-10', 'compra-1');
        [$barato, $caro] = [$compra['animais'][0]->id, $compra['animais'][1]->id];

        $venda = $this->vendas->registrar($this->jose, $this->fazenda, [$barato, $caro], 5000.00, '2026-02-01 10:00:00', 'venda-1')['venda'];
        $this->assertEqualsWithDelta(4000.00, (float) $venda->cpv, 0.01);
        $this->assertSame([$barato => 1000.00, $caro => 3000.00], $this->custosGravados($venda->id));

        $correcao = $this->vendas->corrigir($this->jose, $venda->id, [$caro], 3500.00, 'correcao-1')['correcao'];

        $this->assertEqualsWithDelta(3000.00, (float) $correcao->cpv, 0.01, 'cpv_e_o_custo_do_animal_que_ficou');
        $this->assertEqualsWithDelta(500.00, (float) $correcao->receita_liquida, 0.01);
        $this->assertSame([$caro => 3000.00], $this->custosGravados($correcao->id), 'a_versao_nova_copia_o_custo_dos_que_ficam');
    }

    public function test_correcao_com_dois_lotes_devolve_o_custo_do_proprio_lote(): void
    {
        $loteA = Lote::create(['fazenda_id' => $this->fazenda, 'qtd_animais' => 2, 'custo_aquisicao' => 2000.00]);
        $loteB = Lote::create(['fazenda_id' => $this->fazenda, 'qtd_animais' => 2, 'custo_aquisicao' => 6000.00]);
        $a1 = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $loteA->id, 'status' => 'ativo'])->id;
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $loteA->id, 'status' => 'ativo']);
        $b1 = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $loteB->id, 'status' => 'ativo'])->id;
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $loteB->id, 'status' => 'ativo']);

        $venda = $this->vendas->registrar($this->jose, $this->fazenda, [$a1, $b1], 5000.00, '2026-02-01 10:00:00', 'venda-lotes')['venda'];
        $this->assertSame([$a1 => 1000.00, $b1 => 3000.00], $this->custosGravados($venda->id));
        $this->assertEqualsWithDelta(1000.00, (float) $loteA->fresh()->custo_aquisicao, 0.01);

        $correcao = $this->vendas->corrigir($this->jose, $venda->id, [$b1], 3500.00, 'correcao-lotes')['correcao'];

        $this->assertSame(2, $loteA->fresh()->qtd_animais);
        $this->assertEqualsWithDelta(2000.00, (float) $loteA->fresh()->custo_aquisicao, 0.01, 'lote_A_volta_a_2000');
        $this->assertEqualsWithDelta(3000.00, (float) $correcao->cpv, 0.01);
        // O lote B, de onde o animal continua vendido, não muda.
        $this->assertSame(1, $loteB->fresh()->qtd_animais);
        $this->assertEqualsWithDelta(3000.00, (float) $loteB->fresh()->custo_aquisicao, 0.01);
    }

    public function test_lote_misto_com_avulso_devolve_ao_lote_o_custo_do_lote_e_cpv_do_avulso(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'qtd_animais' => 2, 'custo_aquisicao' => 4000.00]);
        $doLote = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'status' => 'ativo'])->id;
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'status' => 'ativo']);
        $avulso = Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 500, 'status' => 'ativo'])->id;

        $venda = $this->vendas->registrar($this->jose, $this->fazenda, [$doLote, $avulso], 4000.00, '2026-11-01 10:00:00', 'v1')['venda'];
        $this->assertEqualsWithDelta(2500.00, (float) $venda->cpv, 0.01);
        $this->assertSame([$doLote => 2000.00, $avulso => 500.00], $this->custosGravados($venda->id));

        $resultado = $this->vendas->corrigir($this->jose, $venda->id, [$avulso], 2000.00, 'c1');

        $this->assertEqualsWithDelta(500.00, $resultado['novo_cpv'], 0.01, 'cpv_do_avulso_e_o_custo_dele');
        $this->assertSame(2, $lote->fresh()->qtd_animais);
        $this->assertEqualsWithDelta(4000.00, (float) $lote->fresh()->custo_aquisicao, 0.01, 'lote_volta_a_4000_nao_a_3250');
    }

    public function test_venda_de_todo_o_lote_com_centavo_grava_custos_que_somam_o_cpv(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'qtd_animais' => 3, 'custo_aquisicao' => 1000.00]);
        $ids = collect(range(1, 3))->map(fn () => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'status' => 'ativo'])->id)->all();

        $venda = $this->vendas->registrar($this->jose, $this->fazenda, $ids, 2000.00, '2026-11-01 10:00:00', 'v-centavo')['venda'];

        $custos = $this->custosGravados($venda->id);
        $this->assertEqualsWithDelta(1000.00, array_sum($custos), 0.001, 'soma_dos_custos_bate_com_o_cpv_do_lote');
        $this->assertEqualsWithDelta(1000.00, (float) $venda->cpv, 0.001);
        $this->assertEqualsWithDelta(333.33, $custos[$ids[0]], 0.001);
        $this->assertEqualsWithDelta(333.34, $custos[$ids[2]], 0.001, 'o_ultimo_absorve_o_centavo');
    }

    public function test_correcao_encadeada_mantem_o_custo_de_cada_animal(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
        $compra = app(CompraService::class)->registrar($this->jose, $this->fazenda, $fornecedor, [1000.00, 2000.00, 4000.00], '2026-01-10', 'compra-1');
        [$a, $b, $c] = array_map(fn ($x) => $x->id, $compra['animais']);

        $v1 = $this->vendas->registrar($this->jose, $this->fazenda, [$a, $b, $c], 9000.00, '2026-02-01 10:00:00', 'v1')['venda'];
        $v2 = $this->vendas->corrigir($this->jose, $v1->id, [$b, $c], 7000.00, 'c1')['correcao'];
        $v3 = $this->vendas->corrigir($this->jose, $v2->id, [$c], 4500.00, 'c2')['correcao'];

        $this->assertEqualsWithDelta(6000.00, (float) $v2->cpv, 0.01);
        $this->assertEqualsWithDelta(4000.00, (float) $v3->cpv, 0.01);
        $this->assertSame([$c => 4000.00], $this->custosGravados($v3->id));
    }
}
