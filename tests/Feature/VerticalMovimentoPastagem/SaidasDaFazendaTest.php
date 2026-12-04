<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Models\Compra;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Services\GtaService;
use App\Services\MorteService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAp6 e DAp7 (PG04): as saídas lidas de venda, morte, GTA e pagamento com
 * animal. Nada é gravado no piquete: o piquete só fica vazio, na data da
 * saída, quando o último animal dele sai da fazenda, e o `animais.piquete_id`
 * guarda o último lugar. O efeito se vê no descanso do próximo movimento para
 * o mesmo piquete. O gado entra no Retiro em 01/10/2026; hoje é 05/12/2026.
 */
class SaidasDaFazendaTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    private int $retiro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        $this->retiro = $this->piquete('Retiro', 30);
    }

    /** Lote de $n animais dentro do Retiro desde 01/10. @return array{0:int,1:int[]} */
    private function gadoNoRetiro(int $n, string $nome = 'Lote A'): array
    {
        [$lote, $ids] = $this->loteCom($n, $nome);
        $this->moverLoteEm($lote, $this->retiro, '2026-10-01');

        return [$lote, $ids];
    }

    /** O descanso gravado quando um lote novo entra no Retiro hoje. */
    private function proximaEntrada(): object
    {
        [$novo] = $this->loteCom(2, 'Lote que chega');

        return $this->destinoDo($this->moverLoteEm($novo, $this->retiro, '2026-12-05'), $this->retiro);
    }

    public function test_venda_tira_do_piquete_na_data_da_venda(): void
    {
        [, $ids] = $this->gadoNoRetiro(3);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, $ids, 9300.00, '2026-11-20 10:00:00', 'venda-1');

        $destino = $this->proximaEntrada();

        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(15, (int) $destino->dias_vazio);
        $this->assertSame(30, (int) $destino->prazo_descanso);
        $this->assertSame($this->retiro, $this->piqueteDe($ids[0]), 'o último lugar do vendido continua gravado');
    }

    public function test_morte_tira_do_piquete_na_data_da_morte(): void
    {
        [, $ids] = $this->gadoNoRetiro(2);
        app(MorteService::class)->registrar($this->dono, $this->fazenda, $ids, 'acidente', '2026-10-25 08:00:00', 'morte-1');

        $destino = $this->proximaEntrada();

        $this->assertSame('cumprido', $destino->descanso);
        $this->assertSame(41, (int) $destino->dias_vazio);
        $this->assertSame($this->retiro, $this->piqueteDe($ids[1]));
    }

    public function test_gta_concluida_tira_do_piquete_na_data_da_conclusao(): void
    {
        [, $ids] = $this->gadoNoRetiro(4);
        $gta = app(GtaService::class)->registrar($this->dono, $this->fazenda, $ids, 'Frigorífico Boi Gordo', 4, 14800.00, '2026-11-24 09:00:00', 'gta-1')['gta'];
        Carbon::setTestNow('2026-11-25 09:00:00');
        app(GtaService::class)->concluir($this->dono, $gta->id);
        Carbon::setTestNow('2026-12-05 10:00:00');

        $destino = $this->proximaEntrada();

        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(10, (int) $destino->dias_vazio);
    }

    public function test_gta_so_emitida_nao_tira_do_piquete(): void
    {
        [, $ids] = $this->gadoNoRetiro(2);
        app(GtaService::class)->registrar($this->dono, $this->fazenda, $ids, 'Frigorífico Boi Gordo', 2, 7200.00, '2026-11-24 09:00:00', 'gta-1');

        $this->assertSame('ja_ocupado', $this->proximaEntrada()->descanso);
    }

    public function test_pagamento_com_animal_tira_do_piquete_na_data_do_pagamento(): void
    {
        [, $ids] = $this->gadoNoRetiro(1);
        $fornecedor = Fornecedor::create(['nome' => 'Marília Rações'])->id;
        $compra = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $fornecedor,
            'chave_idempotencia' => 'compra-base', 'data_compra' => '2026-01-01', 'valor_total' => 90000,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 90000]);
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => 'dinheiro',
            'valor' => 2750, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
        Carbon::setTestNow('2026-11-27 09:00:00');
        $this->como($this->token)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $ids[0]])->assertOk();
        Carbon::setTestNow('2026-12-05 10:00:00');

        $destino = $this->proximaEntrada();

        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(8, (int) $destino->dias_vazio);
    }

    public function test_venda_de_parte_dos_animais_nao_esvazia_o_piquete(): void
    {
        [, $ids] = $this->gadoNoRetiro(3);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[0], $ids[1]], 6100.00, '2026-11-20 10:00:00', 'venda-1');

        $destino = $this->proximaEntrada();

        $this->assertSame('ja_ocupado', $destino->descanso, 'sobrou um animal no Retiro');
        $this->assertNull($destino->dias_vazio);
    }

    public function test_com_saidas_em_datas_diferentes_vale_a_do_ultimo(): void
    {
        [, $ids] = $this->gadoNoRetiro(3);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[0], $ids[1]], 6100.00, '2026-11-20 10:00:00', 'venda-1');
        app(MorteService::class)->registrar($this->dono, $this->fazenda, [$ids[2]], 'doença', '2026-11-28 07:00:00', 'morte-1');

        $destino = $this->proximaEntrada();

        $this->assertSame('interrompido', $destino->descanso);
        $this->assertSame(7, (int) $destino->dias_vazio, 'o Retiro só ficou vazio em 28/11');
    }

    public function test_a_correcao_da_venda_devolve_o_animal_ao_ultimo_piquete(): void
    {
        [, $ids] = $this->gadoNoRetiro(3);
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, $ids, 9300.00, '2026-11-20 10:00:00', 'venda-1')['venda'];
        app(VendaService::class)->corrigir($this->dono, $venda->id, [$ids[0], $ids[1]], 6200.00, 'correcao-1');

        $this->assertSame($this->retiro, $this->piqueteDe($ids[2]), 'o animal devolvido volta ao último piquete');
        $this->assertSame('ja_ocupado', $this->proximaEntrada()->descanso, 'o piquete deixou de estar vazio');

        // E o movimento seguinte do animal devolvido sai do Retiro.
        $grota = $this->piquete('Grota', 30);
        $movimento = $this->moverAnimaisEm([$ids[2]], $grota, '2026-12-05');
        $this->assertSame([$ids[2] => $this->retiro], $this->origensDo($movimento));
    }

    public function test_a_correcao_da_venda_com_o_ultimo_piquete_arquivado_e_recusada(): void
    {
        [, $ids] = $this->gadoNoRetiro(3);
        $venda = app(VendaService::class)->registrar($this->dono, $this->fazenda, $ids, 8800.00, '2026-11-12 10:00:00', 'venda-1')['venda'];
        // Com todos vendidos o Retiro está vazio e pode ser arquivado.
        $this->arquivamento($this->retiro, 'arquivar', 'arq-retiro')->assertOk();
        $vendasAntes = DB::table('vendas')->count();

        try {
            app(VendaService::class)->corrigir($this->dono, $venda->id, [$ids[0], $ids[2]], 5900.00, 'correcao-2');
            $this->fail('A correção devia ser recusada.');
        } catch (\DomainException $e) {
            $this->assertSame("O boi nº {$ids[1]} volta para o piquete Retiro, que está arquivado: reative o piquete Retiro antes de corrigir a venda.", $e->getMessage());
        }

        $this->assertSame('vendido', DB::table('animais')->where('id', $ids[1])->value('status'));
        $this->assertSame($this->retiro, $this->piqueteDe($ids[1]));
        $this->assertSame($vendasAntes, DB::table('vendas')->count(), 'nenhuma venda nova');

        $this->arquivamento($this->retiro, 'reativar', 'reat-retiro')->assertOk();
        app(VendaService::class)->corrigir($this->dono, $venda->id, [$ids[0], $ids[2]], 5900.00, 'correcao-3');

        $this->assertSame('ativo', DB::table('animais')->where('id', $ids[1])->value('status'));
        $this->assertSame($this->retiro, $this->piqueteDe($ids[1]));
        $lista = $this->como($this->token)->getJson("/api/piquetes?fazenda_id={$this->fazenda}")->assertOk()->json('piquetes');
        $this->assertSame('em_uso', collect($lista)->firstWhere('id', $this->retiro)['situacao']['codigo']);
    }
}
