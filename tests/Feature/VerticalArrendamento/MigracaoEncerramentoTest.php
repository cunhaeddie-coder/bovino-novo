<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\EncerramentoArrendamento;
use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/** Etapa 4, pacote 3 (E4-A3.02, PA10, DE14): a migração do encerramento sobe, desce e sobe; o down() que não cabe PARA. */
class MigracaoEncerramentoTest extends TestCase
{
    use RefreshDatabase;

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/2026_12_16_200002_encerramentos_arrendamento.php';
    }

    private function indice(string $nome): ?array
    {
        foreach (Schema::getIndexes('encerramentos_arrendamento') as $indice) {
            if ($indice['name'] === $nome) {
                return $indice;
            }
        }

        return null;
    }

    /** @return array{0: Fazenda, 1: Usuario, 2: int} */
    private function cenario(): array
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'MT']);
        $usuario = app(AuthService::class)->registrar('Marta', 'marta@fazenda.com', null, 'senha123');
        $fornecedor = DB::table('fornecedores')->insertGetId([
            'nome' => 'Dono da terra', 'fazenda_dona_id' => $fazenda->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $contrato = DB::table('arrendamentos')->insertGetId([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor, 'valor_total' => 1200, 'periodicidade' => 'mensal', 'chave_idempotencia' => 'contrato-1',
            'data_inicio' => '2026-01-01', 'data_fim' => '2026-12-31',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$fazenda, $usuario, $contrato];
    }

    private function encerramento(Fazenda $fazenda, Usuario $usuario, int $contrato, string $chave = 'k1'): EncerramentoArrendamento
    {
        return EncerramentoArrendamento::create([
            'fazenda_id' => $fazenda->id, 'arrendamento_id' => $contrato, 'data' => '2026-06-30',
            'como_terminou' => 'acordo', 'observacao' => null, 'usuario_id' => $usuario->id,
            'forma_pagamento_ids' => [], 'chave_idempotencia' => $chave,
        ]);
    }

    public function test_sobe_com_tabela_colunas_e_indices(): void
    {
        foreach (['id', 'fazenda_id', 'arrendamento_id', 'data', 'como_terminou', 'observacao', 'usuario_id', 'forma_pagamento_ids', 'chave_idempotencia', 'created_at', 'updated_at'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('encerramentos_arrendamento', $coluna), $coluna);
        }

        $chave = $this->indice('encerramentos_arrendamento_fazenda_chave_unique');
        $this->assertNotNull($chave);
        $this->assertTrue($chave['unique']);
        $this->assertSame(['fazenda_id', 'chave_idempotencia'], $chave['columns']);

        $contrato = $this->indice('encerramentos_arrendamento_fazenda_contrato_index');
        $this->assertNotNull($contrato);
        $this->assertSame(['fazenda_id', 'arrendamento_id'], $contrato['columns']);
    }

    public function test_a_chave_nao_se_repete_na_mesma_fazenda(): void
    {
        [$fazenda, $usuario, $contrato] = $this->cenario();
        $this->encerramento($fazenda, $usuario, $contrato);

        $this->expectException(QueryException::class);
        $this->encerramento($fazenda, $usuario, $contrato);
    }

    public function test_o_encerramento_e_imutavel(): void
    {
        [$fazenda, $usuario, $contrato] = $this->cenario();
        $encerramento = $this->encerramento($fazenda, $usuario, $contrato);

        $this->expectException(LogicException::class);
        $encerramento->update(['forma_pagamento_ids' => [1]]);
    }

    public function test_desce_sem_encerramento_e_sobe_de_novo(): void
    {
        $this->migracao()->down();
        $this->assertFalse(Schema::hasTable('encerramentos_arrendamento'));

        $this->migracao()->up();
        $this->assertTrue(Schema::hasTable('encerramentos_arrendamento'));
        $this->assertNotNull($this->indice('encerramentos_arrendamento_fazenda_chave_unique'));
    }

    public function test_o_down_para_com_uma_frase_se_houver_encerramento_e_nao_apaga_nada(): void
    {
        [$fazenda, $usuario, $contrato] = $this->cenario();
        $this->encerramento($fazenda, $usuario, $contrato);

        try {
            $this->migracao()->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 encerramento(s)', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('encerramentos_arrendamento'));
        $this->assertSame(1, DB::table('encerramentos_arrendamento')->count());
    }
}
