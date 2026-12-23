<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Conta;
use App\Models\Lancamento;
use App\Models\Titular;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A4.05: quem lançou e o lançamento que o contrário desfaz. */
class MigracaoLancamentosTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_540005_lancamentos_da_carteira';

    private int $contaId;

    protected function setUp(): void
    {
        parent::setUp();
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $this->contaId = Conta::create(['titular_id' => $titular->id, 'tipo' => 'externa', 'nome' => 'Banco'])->id;
    }

    /** @param  array<string, mixed>  $extra */
    private function lancamento(string $chave, array $extra = []): Lancamento
    {
        return Lancamento::create($extra + [
            'conta_id' => $this->contaId, 'tipo' => 'entrada', 'valor' => 750, 'data_lancamento' => '2026-12-01 10:00:00',
            'descricao' => 'Depósito', 'origem' => 'manual', 'chave_idempotencia' => $chave,
        ]);
    }

    public function test_sobe_desce_e_sobe_com_um_lancamento_de_antes_igual(): void
    {
        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('lancamentos', 'usuario_id'));
        $this->assertFalse(Schema::hasColumn('lancamentos', 'desfaz_lancamento_id'));
        $id = $this->lancamento('l-1')->id;
        $antes = (array) $this->linha($id, 'lancamentos');

        $this->migracao(self::MIGRACAO)->up();

        $depois = (array) $this->linha($id, 'lancamentos');
        $this->assertSame($antes, array_intersect_key($depois, $antes));
        $this->assertNull($depois['usuario_id']);
        $this->assertNull($depois['desfaz_lancamento_id']);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertSame($antes, (array) $this->linha($id, 'lancamentos'));
        $this->migracao(self::MIGRACAO)->up();
        $this->assertTrue(Schema::hasIndex('lancamentos', ['desfaz_lancamento_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('lancamentos', ['conta_id', 'chave_idempotencia'], 'unique'));
    }

    public function test_o_down_para_com_quem_lancou_gravado(): void
    {
        $usuario = $this->usuario();
        $id = $this->lancamento('l-1', ['usuario_id' => $usuario])->id;

        $this->recusaDescer(self::MIGRACAO, '1 lançamento(s)');
        $this->assertSame($usuario, (int) Lancamento::find($id)->usuario_id);
    }

    public function test_o_down_para_com_um_desfeito_gravado(): void
    {
        $original = $this->lancamento('l-1')->id;
        $contrario = $this->lancamento('l-2', ['tipo' => 'saida', 'origem' => 'desfeito', 'desfaz_lancamento_id' => $original])->id;

        $this->recusaDescer(self::MIGRACAO, '1 lançamento(s)');
        $this->assertSame($original, (int) Lancamento::find($contrario)->desfaz_lancamento_id);
    }

    public function test_o_mesmo_lancamento_nao_se_desfaz_duas_vezes_no_banco(): void
    {
        $original = $this->lancamento('l-1')->id;
        $this->lancamento('l-2', ['tipo' => 'saida', 'origem' => 'desfeito', 'desfaz_lancamento_id' => $original]);

        $this->expectException(QueryException::class);
        $this->lancamento('l-3', ['tipo' => 'saida', 'origem' => 'desfeito', 'desfaz_lancamento_id' => $original]);
    }
}
