<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\Fazenda;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 3 (E4-A3.01, DE14): a migração das quatro colunas do arrendamento por parcela sobe,
 * desce e sobe sem perder o contrato, preenche `numero_parcelas` pela conta antiga (truncada) e o
 * down() PARA com `parcelas_antes > 0`, sem apagar nada.
 */
class MigracaoArrendamentoPorParcelaTest extends TestCase
{
    use RefreshDatabase;

    private const COLUNAS = ['valor_parcela', 'numero_parcelas', 'primeiro_vencimento', 'parcelas_antes'];

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/2026_12_16_200001_arrendamento_por_parcela.php';
    }

    private function contrato(Fazenda $fazenda, string $periodicidade, string $inicio, string $fim, string $chave, float $valor): int
    {
        $fornecedor = DB::table('fornecedores')->insertGetId([
            'nome' => 'Dono '.$chave, 'fazenda_dona_id' => $fazenda->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('arrendamentos')->insertGetId([
            'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor, 'valor_total' => $valor,
            'periodicidade' => $periodicidade, 'data_inicio' => $inicio.' 00:00:00', 'data_fim' => $fim.' 00:00:00',
            'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_sobe_com_as_quatro_colunas(): void
    {
        $this->assertTrue(Schema::hasColumns('arrendamentos', self::COLUNAS));

        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'MT']);
        $id = $this->contrato($fazenda, 'mensal', '2026-01-01', '2026-04-01', 'a-1', 3000);
        $linha = DB::table('arrendamentos')->where('id', $id)->first();
        $this->assertNull($linha->valor_parcela);
        $this->assertNull($linha->primeiro_vencimento);
        $this->assertSame(0, (int) $linha->parcelas_antes);

        $modelo = Arrendamento::find($id);
        $this->assertSame(['valor_parcela', 'numero_parcelas', 'primeiro_vencimento', 'parcelas_antes'], array_values(array_intersect(self::COLUNAS, $modelo->getFillable())));
    }

    public function test_desce_sobe_e_desce_de_novo_sem_perder_o_contrato_e_preenche_o_numero_pela_conta_antiga(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'MT']);
        $mensal = $this->contrato($fazenda, 'mensal', '2026-01-01', '2026-07-01', 'a-1', 6123.45);   // 6 meses
        $anual = $this->contrato($fazenda, 'anual', '2026-01-01', '2028-06-15', 'a-2', 54321.99);    // 2 anos e meio: trunca em 2
        $curto = $this->contrato($fazenda, 'mensal', '2026-01-01', '2026-01-20', 'a-3', 777.77);     // menos de 1 mês: max(1, 0)

        $this->migracao()->down();
        foreach (self::COLUNAS as $coluna) {
            $this->assertFalse(Schema::hasColumn('arrendamentos', $coluna), $coluna);
        }
        $this->assertSame(3, DB::table('arrendamentos')->count());
        $this->assertSame('6123.45', number_format((float) DB::table('arrendamentos')->where('id', $mensal)->value('valor_total'), 2, '.', ''));

        $this->migracao()->up();
        $numero = fn (int $id) => (int) DB::table('arrendamentos')->where('id', $id)->value('numero_parcelas');
        $this->assertSame(6, $numero($mensal));
        $this->assertSame(2, $numero($anual), 'a conta antiga trunca');
        $this->assertSame(1, $numero($curto), 'no mínimo 1');
        $this->assertNull(DB::table('arrendamentos')->where('id', $mensal)->value('valor_parcela'));
        $this->assertSame(0, (int) DB::table('arrendamentos')->where('id', $mensal)->value('parcelas_antes'));

        $this->migracao()->down();
        $this->migracao()->up();
        $this->assertTrue(Schema::hasColumns('arrendamentos', self::COLUNAS));
        $this->assertSame(3, DB::table('arrendamentos')->count());
        $this->assertSame(6, $numero($mensal));
        $this->assertSame('54321.99', number_format((float) DB::table('arrendamentos')->where('id', $anual)->value('valor_total'), 2, '.', ''));
    }

    public function test_down_para_com_parcelas_antes_e_nao_apaga_nada(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista', 'estado' => 'MT']);
        $id = $this->contrato($fazenda, 'mensal', '2026-01-01', '2026-12-01', 'a-1', 12000);
        DB::table('arrendamentos')->where('id', $id)->update(['parcelas_antes' => 3, 'valor_parcela' => 1000.50, 'numero_parcelas' => 12]);

        try {
            $this->migracao()->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 contrato(s)', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumns('arrendamentos', self::COLUNAS));
        $this->assertSame(3, (int) DB::table('arrendamentos')->where('id', $id)->value('parcelas_antes'), 'parar não apaga nada');

        // Controle negativo: sem parcelas_antes, desce.
        DB::table('arrendamentos')->where('id', $id)->update(['parcelas_antes' => 0]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('arrendamentos', 'parcelas_antes'));
        $this->assertSame(1, DB::table('arrendamentos')->count());
    }
}
