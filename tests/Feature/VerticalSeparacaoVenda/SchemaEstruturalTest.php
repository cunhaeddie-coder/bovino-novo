<?php

namespace Tests\Feature\VerticalSeparacaoVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Gta;
use App\Models\SeparacaoVenda;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * Teste do schema, antes de qualquer SeparacaoVendaService —
 * SCHEMA-CONTRATO-SEPARACAO-VENDA.md. Mesma filosofia dos 7 verticais
 * anteriores: testa que o schema em si (migrations + guards de Model) só
 * permite os estados que o contrato descreve — nunca chama um Service.
 */
class SchemaEstruturalTest extends TestCase
{
    use RefreshDatabase;

    public function test_separacao_so_pode_ser_concluida_com_venda_id(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A']);
        $a1 = Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => null, 'custo_aquisicao' => 100, 'status' => 'ativo']);

        $this->assertThrows(
            fn () => SeparacaoVenda::create([
                'fazenda_id' => $fazenda->id, 'animal_ids' => [$a1->id], 'valor_total' => 1000,
                'status' => 'concluida', 'data_separacao' => '2026-01-01 10:00:00', 'chave_idempotencia' => 'x',
            ]),
            LogicException::class
        );
    }

    public function test_separacao_concluida_e_terminal(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A']);
        $a1 = Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => null, 'custo_aquisicao' => 100, 'status' => 'ativo']);
        $venda = Venda::create([
            'fazenda_id' => $fazenda->id, 'chave_idempotencia' => 'venda-x', 'animal_ids' => [$a1->id],
            'data_venda' => '2026-01-01 10:00:00', 'valor_bruto' => 1000, 'cpv' => 100,
            'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => 900,
        ]);
        $separacao = SeparacaoVenda::create([
            'fazenda_id' => $fazenda->id, 'animal_ids' => [$a1->id], 'valor_total' => 1000,
            'status' => 'concluida', 'data_separacao' => '2026-01-01 10:00:00', 'data_conclusao' => '2026-01-01 11:00:00',
            'venda_id' => $venda->id, 'chave_idempotencia' => 'x',
        ]);

        $this->assertThrows(
            fn () => $separacao->update(['valor_total' => 999]),
            LogicException::class
        );
    }

    public function test_separacao_aberta_aceita_transicao_normal_para_concluida(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A']);
        $a1 = Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => null, 'custo_aquisicao' => 100, 'status' => 'ativo']);
        $venda = Venda::create([
            'fazenda_id' => $fazenda->id, 'chave_idempotencia' => 'venda-x', 'animal_ids' => [$a1->id],
            'data_venda' => '2026-01-01 10:00:00', 'valor_bruto' => 1000, 'cpv' => 100,
            'deducao_fiscal' => 0, 'fiscal_e_premissa' => true, 'receita_liquida' => 900,
        ]);
        $separacao = SeparacaoVenda::create([
            'fazenda_id' => $fazenda->id, 'animal_ids' => [$a1->id], 'valor_total' => 1000,
            'status' => 'aberta', 'data_separacao' => '2026-01-01 10:00:00', 'chave_idempotencia' => 'x',
        ]);

        $separacao->update(['status' => 'concluida', 'venda_id' => $venda->id, 'data_conclusao' => '2026-01-01 11:00:00']);
        $this->assertSame('concluida', $separacao->fresh()->status);
    }

    public function test_pacote_cinco_aberta_cancela_e_volta_virou_gta_exige_gta_e_a_concluida_nao_reabre(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A']);
        $a1 = Animal::create(['fazenda_id' => $fazenda->id, 'lote_id' => null, 'custo_aquisicao' => 100, 'status' => 'ativo']);
        $separacao = SeparacaoVenda::create([
            'fazenda_id' => $fazenda->id, 'animal_ids' => [$a1->id], 'valor_total' => 1000,
            'status' => 'aberta', 'data_separacao' => '2026-01-01 10:00:00', 'chave_idempotencia' => 'x',
        ]);

        // Cancelar exige a data; com ela a separação cancela e só volta a aberta (o desfazer do cancelamento).
        $this->assertThrows(fn () => $separacao->update(['status' => 'cancelada']), LogicException::class);
        $separacao = $separacao->fresh();
        $separacao->update(['status' => 'cancelada', 'cancelada_em' => '2026-01-02 10:00:00', 'motivo_cancelamento' => 'desistiu']);
        $this->assertThrows(fn () => $separacao->update(['valor_total' => 999]), LogicException::class);
        $separacao = $separacao->fresh();
        $separacao->update(['status' => 'aberta', 'cancelada_em' => null, 'motivo_cancelamento' => null]);
        $this->assertSame('aberta', $separacao->fresh()->status);

        // Virou a GTA exige o gta_id e fecha de vez.
        $this->assertThrows(fn () => $separacao->update(['status' => 'virou_gta']), LogicException::class);
        $separacao = $separacao->fresh();
        $fazendaId = $fazenda->id;
        $gta = Gta::create([
            'fazenda_id' => $fazendaId, 'animal_ids' => [$a1->id], 'destino' => 'Frigorífico X',
            'quantidade_declarada' => 1, 'valor_bruto' => 1000, 'status' => 'emitida',
            'data_emissao' => '2026-01-01 10:00:00', 'chave_idempotencia' => 'gta-x',
        ]);
        $separacao->update(['status' => 'virou_gta', 'gta_id' => $gta->id]);
        $this->assertSame('virou_gta', $separacao->fresh()->status);
        $this->assertThrows(fn () => $separacao->update(['status' => 'aberta']), LogicException::class);
        $separacao = $separacao->fresh();
        $this->assertThrows(fn () => $separacao->update(['valor_total' => 1]), LogicException::class);
        $separacao = $separacao->fresh();
    }
}
