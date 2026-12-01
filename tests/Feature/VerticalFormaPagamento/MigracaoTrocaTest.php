<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * DA26 / caso 19 da DA32 (1d, 01/12/2026): a migração das colunas da troca
 * desce e sobe com o preenchimento do valor da troca, o banco segura a 2ª
 * diferença da mesma parcela e as guardas do modelo recusam as combinações
 * impossíveis.
 */
class MigracaoTrocaTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_01_100001_alter_formas_pagamento_add_troca.php';
    }

    private function obrigacao(): ObrigacaoFinanceira
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT']);
        $fornecedor = Fornecedor::create(['nome' => 'Marília '.uniqid()]);
        $compra = Compra::create([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor->id,
            'chave_idempotencia' => 'compra-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => 90000,
        ]);

        return ObrigacaoFinanceira::create(['fazenda_id' => $fazenda->id, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => 90000]);
    }

    private function animal(int $fazendaId): Animal
    {
        return Animal::create(['fazenda_id' => $fazendaId, 'lote_id' => null, 'custo_aquisicao' => 2000, 'status' => 'vendido']);
    }

    private function dados(ObrigacaoFinanceira $obrigacao, array $extra = []): array
    {
        return array_merge([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => 'dinheiro',
            'valor' => 1250, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ], $extra);
    }

    private function paga(ObrigacaoFinanceira $obrigacao, array $extra = []): FormaPagamento
    {
        return FormaPagamento::create($this->dados($obrigacao, array_merge([
            'pago_em' => '2026-01-12', 'meio_liquidacao' => 'especie', 'valor_liquidado_reais' => 1250,
            'animal_id' => $this->animal($obrigacao->fazenda_id)->id, 'valor_troca' => 1250,
        ], $extra)));
    }

    public function test_desce_semeia_no_modelo_antigo_sobe_e_preenche_so_a_de_especie(): void
    {
        $migracao = $this->migracao();
        $obrigacao = $this->obrigacao();
        $animal = $this->animal($obrigacao->fazenda_id)->id;

        $migracao->down();
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'valor_troca'));
        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'diferenca_de_forma_pagamento_id'));

        $agora = now();
        $base = [
            'obrigacao_financeira_id' => $obrigacao->id, 'unidade' => 'dinheiro', 'data' => '2026-01-10',
            'vencimento' => '2026-02-10', 'pago_em' => '2026-01-12', 'created_at' => $agora, 'updated_at' => $agora,
        ];
        $especie = DB::table('formas_pagamento')->insertGetId($base + [
            'nome' => 'com animal', 'valor' => 1250, 'meio_liquidacao' => 'especie', 'valor_liquidado_reais' => 1250, 'animal_id' => $animal,
        ]);
        $dinheiro = DB::table('formas_pagamento')->insertGetId($base + [
            'nome' => 'em dinheiro', 'valor' => 3180, 'meio_liquidacao' => 'dinheiro', 'valor_liquidado_reais' => 3180,
        ]);
        $pendente = DB::table('formas_pagamento')->insertGetId([
            'obrigacao_financeira_id' => $obrigacao->id, 'unidade' => 'dinheiro', 'data' => '2026-01-10',
            'vencimento' => '2026-03-10', 'nome' => 'aberta', 'valor' => 700, 'created_at' => $agora, 'updated_at' => $agora,
        ]);

        $migracao->up();

        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'valor_troca'));
        $this->assertTrue(Schema::hasColumn('formas_pagamento', 'diferenca_de_forma_pagamento_id'));
        $valor = fn (int $id) => DB::table('formas_pagamento')->where('id', $id)->value('valor_troca');
        $this->assertSame(1250.00, round((float) $valor($especie), 2));
        $this->assertNull($valor($dinheiro));
        $this->assertNull($valor($pendente));
        $this->assertSame(3, DB::table('formas_pagamento')->count(), 'descer e subir não perde nenhuma parcela');
    }

    public function test_o_banco_recusa_a_segunda_diferenca_da_mesma_parcela(): void
    {
        $obrigacao = $this->obrigacao();
        $origem = $this->paga($obrigacao, ['valor_troca' => 2480]);
        FormaPagamento::create($this->dados($obrigacao, ['nome' => 'Diferença da troca: parcela', 'valor' => 1230, 'diferenca_de_forma_pagamento_id' => $origem->id]));

        $this->expectException(QueryException::class);
        FormaPagamento::create($this->dados($obrigacao, ['nome' => 'Diferença da troca: outra', 'valor' => 400, 'diferenca_de_forma_pagamento_id' => $origem->id]));
    }

    public function test_guarda_recusa_especie_paga_sem_valor_da_troca(): void
    {
        $obrigacao = $this->obrigacao();

        $this->expectException(LogicException::class);
        $this->paga($obrigacao, ['valor_troca' => null]);
    }

    public function test_guarda_recusa_valor_da_troca_menor_que_o_quitado(): void
    {
        $obrigacao = $this->obrigacao();

        $this->expectException(LogicException::class);
        $this->paga($obrigacao, ['valor_liquidado_reais' => 1250, 'valor_troca' => 1249.99]);
    }

    public function test_guarda_aceita_valor_da_troca_igual_ou_maior_que_o_quitado(): void
    {
        $obrigacao = $this->obrigacao();

        $igual = $this->paga($obrigacao, ['valor_troca' => 1250]);
        $maior = $this->paga($obrigacao, ['valor_troca' => 2480]);

        $this->assertEqualsWithDelta(1250.00, (float) $igual->fresh()->valor_troca, 0.001);
        $this->assertEqualsWithDelta(2480.00, (float) $maior->fresh()->valor_troca, 0.001);
    }

    public function test_guarda_recusa_valor_da_troca_em_parcela_pendente(): void
    {
        $obrigacao = $this->obrigacao();

        $this->expectException(LogicException::class);
        FormaPagamento::create($this->dados($obrigacao, ['valor_troca' => 1250]));
    }

    public function test_guarda_recusa_valor_da_troca_em_parcela_paga_em_dinheiro(): void
    {
        $obrigacao = $this->obrigacao();

        $this->expectException(LogicException::class);
        FormaPagamento::create($this->dados($obrigacao, [
            'pago_em' => '2026-01-12', 'meio_liquidacao' => 'dinheiro', 'valor_liquidado_reais' => 1250, 'valor_troca' => 1250,
        ]));
    }

    public function test_guarda_recusa_diferenca_em_arroba(): void
    {
        $obrigacao = $this->obrigacao();
        $origem = $this->paga($obrigacao);

        $this->expectException(LogicException::class);
        FormaPagamento::create($this->dados($obrigacao, ['unidade' => 'arroba', 'valor' => 4, 'diferenca_de_forma_pagamento_id' => $origem->id]));
    }

    public function test_guarda_recusa_diferenca_da_propria_parcela(): void
    {
        $obrigacao = $this->obrigacao();
        $parcela = FormaPagamento::create($this->dados($obrigacao));

        $this->expectException(LogicException::class);
        $parcela->update(['diferenca_de_forma_pagamento_id' => $parcela->id]);
    }

    public function test_descer_nao_perde_parcela_nem_historico(): void
    {
        $obrigacao = $this->obrigacao();
        $origem = $this->paga($obrigacao, ['valor_troca' => 2480]);
        FormaPagamento::create($this->dados($obrigacao, ['nome' => 'Diferença da troca: x', 'valor' => 1230, 'diferenca_de_forma_pagamento_id' => $origem->id]));

        $this->migracao()->down();

        $this->assertFalse(Schema::hasColumn('formas_pagamento', 'valor_troca'));
        $this->assertSame(2, DB::table('formas_pagamento')->count());
    }
}
