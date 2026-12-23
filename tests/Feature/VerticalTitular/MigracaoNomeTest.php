<?php

namespace Tests\Feature\VerticalTitular;

use App\Models\Titular;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A3.01: o nome do titular, nulo até a primeira verificação. */
class MigracaoNomeTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_530001_nome_do_titular';

    public function test_sobe_desce_e_sobe_com_um_titular_gravado(): void
    {
        $id = Titular::create(['documento' => '12345678909', 'tipo_documento' => 'cpf'])->id;

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('titulares', 'nome'));
        $this->migracao(self::MIGRACAO)->up();

        $titular = Titular::findOrFail($id);
        $this->assertNull($titular->nome);
        $this->assertSame('12345678909', $titular->documento);

        $titular->update(['nome' => 'Ribeiro Agropecuária Ltda.']);
        $this->assertSame('Ribeiro Agropecuária Ltda.', $titular->fresh()->nome);
    }

    public function test_o_down_para_com_nome_gravado(): void
    {
        Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj', 'nome' => 'Ribeiro Agropecuária Ltda.']);

        $this->recusaDescer(self::MIGRACAO, '1 titular(es)');
        $this->assertSame('Ribeiro Agropecuária Ltda.', Titular::sole()->nome);
    }
}
