<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Conta;
use App\Models\Lancamento;
use App\Models\Titular;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A4.04: quem criou a conta e o dia do saldo de abertura. */
class MigracaoContasTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_540004_contas_da_carteira';

    /** @param  array<string, mixed>  $extra */
    private function conta(array $extra = []): Conta
    {
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);

        return Conta::create($extra + ['titular_id' => $titular->id, 'tipo' => 'externa', 'nome' => 'Banco do Brasil', 'chave_idempotencia' => 'conta-1']);
    }

    public function test_sobe_desce_e_sobe_com_uma_conta_e_um_lancamento_de_antes_iguais(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('contas', 'usuario_id'));
        $this->assertFalse(Schema::hasColumn('contas', 'aberta_em'));
        $id = $this->conta()->id;
        $lancamento = Lancamento::create([
            'conta_id' => $id, 'tipo' => 'entrada', 'valor' => 750, 'data_lancamento' => '2026-12-01 10:00:00', 'descricao' => 'Depósito',
            'origem' => 'manual', 'chave_idempotencia' => 'l-1',
        ])->id;
        $antes = (array) $this->linha($id, 'contas');

        $this->migracao(self::MIGRACAO)->up();

        $depois = (array) $this->linha($id, 'contas');
        $this->assertSame($antes, array_intersect_key($depois, $antes));
        $this->assertNull($depois['usuario_id']);
        $this->assertNull($depois['aberta_em']);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertSame($antes, (array) $this->linha($id, 'contas'));
        $this->assertSame($id, (int) DB::table('lancamentos')->where('id', $lancamento)->value('conta_id'));
        $this->migracao(self::MIGRACAO)->up();
        $this->assertTrue(Schema::hasColumn('contas', 'usuario_id'));
        $this->assertTrue(Schema::hasColumn('contas', 'aberta_em'));
        // A tabela que voltou continua com o índice único da chave.
        $this->assertTrue(Schema::hasIndex('contas', ['titular_id', 'chave_idempotencia'], 'unique'));
    }

    public function test_o_down_para_com_quem_criou_gravado(): void
    {
        $usuario = $this->usuario();
        $id = $this->conta(['usuario_id' => $usuario])->id;

        $this->recusaDescer(self::MIGRACAO, '1 conta(s)');
        $this->assertSame($usuario, (int) Conta::find($id)->usuario_id);
    }

    public function test_o_down_para_com_o_dia_da_abertura_gravado(): void
    {
        $id = $this->conta(['aberta_em' => '2027-02-01'])->id;

        $this->recusaDescer(self::MIGRACAO, '1 conta(s)');
        $this->assertSame('2027-02-01', Conta::find($id)->aberta_em);
    }

    public function test_quem_criou_precisa_ser_um_usuario(): void
    {
        $this->expectException(QueryException::class);
        $this->conta(['usuario_id' => 999]);
    }
}
