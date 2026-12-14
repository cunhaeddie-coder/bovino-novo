<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\OrdemFrete;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * DAr10 (RT03) — GET /api/formas-pagamento traz, em cada item, a `origem` da
 * conta (a mesma de "Pagos e recebidos"), com ou sem o filtro de status.
 */
class PendentesComOrigemTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function animal(int $fazenda, float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    private function parcelas(array $valores): array
    {
        return collect($valores)->map(fn ($v, $k) => ['nome' => "p{$k}", 'valor' => $v, 'vencimento' => '2026-12-20', 'pago' => false])->all();
    }

    public function test_parcelas_do_mesmo_vencimento_voltam_sempre_na_ordem_dos_ids(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('ana@x.com');
        $ordem = OrdemFrete::create(['fazenda_id' => $fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => 'ordem-dos-ids']);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'ordem_frete_id' => $ordem->id, 'direcao' => 'a_pagar', 'valor' => 1100.00]);
        $ids = [];
        foreach ([410.00, 290.00, 400.00] as $i => $valor) {
            $ids[] = FormaPagamento::create(['obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'Parcela '.($i + 1), 'unidade' => 'dinheiro', 'valor' => $valor, 'data' => '2026-11-06', 'vencimento' => '2026-12-20'])->id;
        }

        for ($leitura = 0; $leitura < 3; $leitura++) {
            $r = $this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}")->assertOk();
            $this->assertSame($ids, collect($r->json('formas_pagamento'))->pluck('id')->all());
        }
    }

    public function test_cada_conta_pendente_traz_de_onde_veio_e_a_de_outra_fazenda_nao_aparece(): void
    {
        [$fazenda, $usuario, $token] = $this->fazendaComDono('ana@x.com');
        [$outra, $usuarioOutra] = $this->fazendaComDono('beto@x.com');

        $casa = Fornecedor::create(['nome' => 'Casa Veterinária Cerrado', 'fazenda_dona_id' => $fazenda])->id;
        $insumo = app(CompraInsumoService::class)->registrar($usuario, $fazenda, $casa, [
            ['insumo_novo' => ['nome' => 'Vermífugo', 'unidade' => 'frasco'], 'quantidade' => 8, 'valor_unitario' => 47.50],
        ], '2026-11-12', 'pend-ci-1');
        // a compra de insumo nasce à vista e paga: reabre a parcela para ficar pendente
        FormaPagamento::query()->whereHas('obrigacaoFinanceira', fn ($q) => $q->where('compra_insumo_id', $insumo['compra']->id))->update(['pago_em' => null]);

        $v1 = $this->animal($fazenda, 90)->id;
        $v2 = $this->animal($fazenda, 95)->id;
        $venda = app(VendaService::class)->registrar($usuario, $fazenda, [$v1, $v2], 7000.00, '2026-11-03 09:00:00', 'pend-venda', $this->parcelas([7000.00]))['venda'];

        $santaFe = Fornecedor::create(['nome' => 'Agropecuária Santa Fé']);
        $compra = app(CompraService::class)->registrar($usuario, $fazenda, $santaFe->id, [2000, 1800], '2026-11-05 09:00:00', 'pend-compra', $this->parcelas([1900, 1900]))['compra'];

        $ordem = OrdemFrete::create(['fazenda_id' => $fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => 'pend-frete']);
        $obrigacaoFrete = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'ordem_frete_id' => $ordem->id, 'direcao' => 'a_pagar', 'valor' => 618.45]);
        FormaPagamento::create(['obrigacao_financeira_id' => $obrigacaoFrete->id, 'nome' => 'Frete #1', 'unidade' => 'dinheiro', 'valor' => 618.45, 'data' => '2026-11-06', 'vencimento' => '2026-12-20']);

        // de outra fazenda: não pode aparecer
        $this->parcela($outra, 'a_pagar', 500, 'à vista');

        $r = $this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}&status=pendente")->assertOk();
        $itens = collect($r->json('formas_pagamento'));
        $this->assertCount(5, $itens);

        $porTipo = $itens->groupBy(fn ($i) => $i['origem']['tipo']);

        $ci = $porTipo['compra_insumo']->sole()['origem'];
        $this->assertSame($insumo['compra']->id, $ci['id']);
        $this->assertSame('Casa Veterinária Cerrado', $ci['outra_parte']);
        $this->assertFalse($ci['desfeita']);

        $ve = $porTipo['venda']->sole()['origem'];
        $this->assertSame($venda->id, $ve['id']);
        $this->assertSame(2, $ve['animais']);
        $this->assertFalse($ve['corrigida']);

        $co = $porTipo['compra'];
        $this->assertCount(2, $co);
        foreach ($co as $item) {
            $this->assertSame($compra->id, $item['origem']['id']);
            $this->assertSame('Agropecuária Santa Fé', $item['origem']['outra_parte']);
            $this->assertSame(2, $item['origem']['animais']);
        }

        $fr = $porTipo['frete']->sole()['origem'];
        $this->assertSame($ordem->id, $fr['id']);
        $this->assertNull($fr['outra_parte']);

        // a obrigação continua rasa, como antes: as relações que servem à origem não vão na resposta
        foreach ($itens as $item) {
            $this->assertArrayHasKey('obrigacao_financeira', $item);
            foreach (['venda', 'compra', 'compra_insumo', 'compra_insumo_desfeita'] as $relacao) {
                $this->assertArrayNotHasKey($relacao, $item['obrigacao_financeira']);
            }
        }

        // sem o filtro de status a origem também vem
        $todos = collect($this->como($token)->getJson("/api/formas-pagamento?fazenda_id={$fazenda}")->json('formas_pagamento'));
        $this->assertCount(5, $todos);
        $this->assertSame(5, $todos->filter(fn ($i) => isset($i['origem']['tipo']))->count());
    }
}
