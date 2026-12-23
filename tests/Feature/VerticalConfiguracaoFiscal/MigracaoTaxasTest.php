<?php

namespace Tests\Feature\VerticalConfiguracaoFiscal;

use App\Models\ResponsavelFiscal;
use App\Models\TaxaDaVendaHistorico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A4.01: o histórico da taxa da venda e a cópia da taxa que a fazenda já tinha. */
class MigracaoTaxasTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_540001_taxas_da_venda';

    private int $comTaxa;

    private int $semTaxa;

    private int $usuarioId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->comTaxa = $this->fazenda();
        $this->semTaxa = $this->fazenda('Fazenda Santa Rita');
        $this->usuarioId = $this->usuario();
        DB::table('fazendas')->where('id', $this->comTaxa)->update(['fuso' => 'America/Cuiaba']);
        $this->migracao(self::MIGRACAO)->down();
        // 02:30 UTC de 05/10 ainda é 04/10 em Mato Grosso: o dia é o da fazenda.
        $this->responsavel($this->comTaxa, 0.02);
        $this->responsavel($this->semTaxa, null);
    }

    private function responsavel(int $fazenda, ?float $taxa): void
    {
        DB::table('responsavel_fiscal')->insert([
            'fazenda_id' => $fazenda, 'usuario_id' => $this->usuarioId, 'taxa_venda_animal' => $taxa, 'taxa_e_premissa' => $taxa === null,
            'created_at' => '2026-09-01 12:00:00', 'updated_at' => '2026-10-05 02:30:00',
        ]);
    }

    private function fiscal(): array
    {
        return DB::table('responsavel_fiscal')->orderBy('fazenda_id')->get()->map(fn ($linha) => (array) $linha)->all();
    }

    public function test_sobe_copia_so_a_taxa_que_existe_desce_sem_mexer_no_responsavel_e_sobe(): void
    {
        $antes = $this->fiscal();

        $this->migracao(self::MIGRACAO)->up();

        $linha = TaxaDaVendaHistorico::sole();
        $this->assertSame($this->comTaxa, (int) $linha->fazenda_id);
        $this->assertSame('0.0200', $linha->taxa);
        $this->assertSame('2026-10-04', $linha->vale_a_partir_de);
        $this->assertSame('vendedor', $linha->quem_paga_padrao);
        $this->assertSame($this->usuarioId, (int) $linha->usuario_id);
        $this->assertSame('2026-10-05 02:30:00', $linha->created_at->format('Y-m-d H:i:s'));
        $this->assertSame($antes, $this->fiscal());

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasTable('taxas_da_venda'));
        $this->assertSame($antes, $this->fiscal());

        $this->migracao(self::MIGRACAO)->up();
        $this->assertSame(1, TaxaDaVendaHistorico::count());
        $this->assertTrue(Schema::hasIndex('taxas_da_venda', ['fazenda_id', 'vale_a_partir_de']));
    }

    public function test_o_down_para_com_taxa_gravada_depois(): void
    {
        $this->migracao(self::MIGRACAO)->up();
        TaxaDaVendaHistorico::create([
            'fazenda_id' => $this->comTaxa, 'taxa' => 0.023, 'vale_a_partir_de' => '2027-03-01', 'quem_paga_padrao' => 'comprador',
            'usuario_id' => $this->usuarioId,
        ]);

        $this->recusaDescer(self::MIGRACAO, '1 taxa(s)');
        $this->assertSame(2, TaxaDaVendaHistorico::count());
    }

    public function test_o_down_para_quando_o_responsavel_ja_nao_guarda_a_taxa_copiada(): void
    {
        $this->migracao(self::MIGRACAO)->up();
        ResponsavelFiscal::find($this->comTaxa)->update(['taxa_venda_animal' => 0.015]);

        $this->recusaDescer(self::MIGRACAO, '1 taxa(s)');
        $this->assertSame('0.0200', TaxaDaVendaHistorico::sole()->taxa);
    }

    public function test_a_linha_do_historico_nao_se_altera_nem_se_apaga(): void
    {
        $this->migracao(self::MIGRACAO)->up();
        $linha = TaxaDaVendaHistorico::sole();

        foreach ([fn () => $linha->update(['taxa' => 0.05]), fn () => $linha->delete()] as $acao) {
            try {
                $acao();
                $this->fail('o modelo devia recusar');
            } catch (LogicException $e) {
                $this->assertStringContainsString('é um fato', $e->getMessage());
            }
        }
    }
}
