<?php

namespace Tests\Feature\VerticalConfiguracaoFiscal;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\LancamentoFiscal;
use App\Models\Papel;
use App\Models\ResponsavelFiscal;
use App\Models\TaxaDaVendaHistorico;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\ConfiguracaoFiscalService;
use App\Services\VendaService;
use App\Support\Fiscal\TaxaDaVenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * E5-A4.06 (IM1, DQ10, INV-028, INV-062): a taxa da venda com histórico, só do dono, com "Vale a partir de" e o "quem paga" padrão.
 */
class TaxaComHistoricoTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private int $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 15:00:00');
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda São João'])->id;
        $this->dono = Usuario::create(['nome' => 'Ana Ribeiro'])->id;
        $this->gerente = Usuario::create(['nome' => 'Bruno Lima'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
    }

    private function servico(): ConfiguracaoFiscalService
    {
        return app(ConfiguracaoFiscalService::class);
    }

    private function definir(float $taxa, string $desde, string $chave, string $quemPaga = 'vendedor'): array
    {
        return $this->servico()->definirTaxa($this->dono, $this->fazenda, $taxa, $desde, $quemPaga, $chave);
    }

    private function vender(float $valor, string $dia): Venda
    {
        $animal = Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => 800, 'status' => 'ativo'])->id;

        return app(VendaService::class)->registrar($this->dono, $this->fazenda, [$animal], $valor, $dia.' 10:00:00', "venda-{$dia}-{$valor}")['venda'];
    }

    public function test_a_taxa_do_dia_e_a_de_maior_vale_a_partir_de_e_no_empate_a_mais_nova(): void
    {
        $this->definir(0.015, '2027-01-01', 't1');
        $this->definir(0.023, '2027-03-01', 't2', 'comprador');

        $this->assertNull(TaxaDaVenda::em($this->fazenda, '2026-12-31'));
        $this->assertSame('0.0150', TaxaDaVenda::em($this->fazenda, '2027-02-20')->taxa);
        $this->assertSame('0.0230', TaxaDaVenda::em($this->fazenda, '2027-03-01')->taxa);
        $this->assertSame('0.0230', TaxaDaVenda::em($this->fazenda, '2027-03-05')->taxa);

        $this->definir(0.018, '2027-03-01', 't3');
        $this->assertSame('0.0180', TaxaDaVenda::em($this->fazenda, '2027-03-05')->taxa);
        $this->assertSame(3, TaxaDaVendaHistorico::count());
        $this->assertSame(1, ResponsavelFiscal::count());
    }

    public function test_o_gerente_le_e_nao_grava_e_o_historico_diz_quem_mudou_e_quem_trocou(): void
    {
        $this->definir(0.015, '2027-01-01', 't1');
        $this->definir(0.018, '2027-04-01', 't2');
        $this->definir(0.023, '2027-04-01', 't3', 'comprador');

        $leitura = $this->servico()->ler($this->gerente, $this->fazenda);

        $this->assertSame('0.0150', $leitura['atual']['taxa']);
        $this->assertSame('2027-01-01', $leitura['atual']['vale_a_partir_de']);
        $this->assertSame([['0.0230', '2027-04-01', 'comprador']], array_map(fn ($p) => [$p['taxa'], $p['vale_a_partir_de'], $p['quem_paga_padrao']], $leitura['proximas']));
        $this->assertSame(['0.0230', '0.0180', '0.0150'], array_column($leitura['historico'], 'taxa'));
        $this->assertSame([null, 'Ana Ribeiro', null], array_column($leitura['historico'], 'trocada_no_mesmo_dia_por'));
        $this->assertSame('Ana Ribeiro', $leitura['historico'][0]['registrado_por']);

        $this->expectException(FazendaNaoEncontrada::class);
        $this->servico()->definirTaxa($this->gerente, $this->fazenda, 0.02, '2027-03-10', 'vendedor', 't4');
    }

    public function test_im1_devolve_as_vendas_ja_lancadas_e_nao_muda_o_fiscal_gravado(): void
    {
        $this->definir(0.015, '2027-01-01', 't1');
        $antes = $this->vender(10000.00, '2027-02-20');
        $primeira = $this->vender(30000.00, '2027-03-02');
        $segunda = $this->vender(41000.00, '2027-03-05');
        $anulada = $this->vender(5000.00, '2027-03-06');
        app(VendaService::class)->anular($this->dono, $anulada->id, 'anular-1');

        $resposta = $this->definir(0.023, '2027-03-01', 't2');

        $this->assertSame([$primeira->id, $segunda->id], array_column($resposta['vendas_ja_lancadas'], 'id'));
        $this->assertSame(['450.00', '615.00'], array_column($resposta['vendas_ja_lancadas'], 'imposto'));
        $this->assertSame('0.0150', $resposta['vendas_ja_lancadas'][0]['taxa_aplicada']);
        foreach ([$antes, $primeira, $segunda] as $venda) {
            $this->assertEqualsWithDelta(0.015, (float) LancamentoFiscal::where('venda_id', $venda->id)->sole()->taxa_aplicada, 0.00001, 'INV-062');
        }
    }

    public function test_o_reenvio_com_a_mesma_chave_devolve_a_ja_gravada(): void
    {
        $primeiro = $this->definir(0.015, '2027-01-01', 't1');
        $segundo = $this->definir(0.027, '2027-02-01', 't1');

        $this->assertFalse($primeiro['reenvio_detectado']);
        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['taxa']['id'], $segundo['taxa']['id']);
        $this->assertSame('0.0150', $segundo['taxa']['taxa']);
        $this->assertSame(1, TaxaDaVendaHistorico::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'taxa_da_venda_definida')->count());
    }

    public function test_a_chave_de_outra_operacao_e_recusada(): void
    {
        $this->vender(10000.00, '2027-02-20');

        $this->expectExceptionMessage('A chave de reenvio já pertence a outra operação: nenhum efeito aplicado.');
        $this->definir(0.015, '2027-01-01', 'venda-2027-02-20-10000');
    }

    public static function recusas(): array
    {
        $porcentagem = 'Use uma porcentagem de 0 a 30, com até duas casas.';

        return [
            'mais de 30%' => [0.3001, '2027-03-10', 'vendedor', $porcentagem],
            'negativa' => [-0.0001, '2027-03-10', 'vendedor', $porcentagem],
            'três casas na porcentagem' => [0.01505, '2027-03-10', 'vendedor', $porcentagem],
            'mais de um ano à frente' => [0.015, '2028-03-11', 'vendedor', 'Escolha uma data até 10/03/2028.'],
            'sem data' => [0.015, '', 'vendedor', 'Informe a data.'],
            'quem paga' => [0.015, '2027-03-10', 'outro', 'Quem paga o imposto?'],
        ];
    }

    #[DataProvider('recusas')]
    public function test_recusas_sem_efeito(float $taxa, string $desde, string $quemPaga, string $frase): void
    {
        try {
            $this->definir($taxa, $desde, 't1', $quemPaga);
            $this->fail('devia recusar');
        } catch (DomainException $e) {
            $this->assertSame($frase, $e->getMessage());
        }
        $this->assertSame(0, TaxaDaVendaHistorico::count());
        $this->assertSame(0, ResponsavelFiscal::count());
    }

    public function test_os_limites_passam(): void
    {
        $this->definir(0.30, '2028-03-10', 't1');
        $this->definir(0.0, '2027-01-01', 't2');

        $this->assertSame(2, TaxaDaVendaHistorico::count());
    }

    public function test_as_rotas_leem_e_gravam(): void
    {
        $token = Usuario::findOrFail($this->dono)->createToken('teste')->plainTextToken;
        $corpo = ['fazenda_id' => $this->fazenda, 'taxa' => 0.0163, 'vale_a_partir_de' => '2027-03-01', 'quem_paga_padrao' => 'comprador', 'chave_idempotencia' => 'rota-1'];

        $this->withToken($token)->postJson('/api/fiscal/taxa-da-venda', $corpo)->assertCreated()
            ->assertJsonPath('taxa.taxa', '0.0163')->assertJsonPath('vendas_ja_lancadas', []);
        $this->withToken($token)->postJson('/api/fiscal/taxa-da-venda', $corpo)->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->withToken($token)->getJson("/api/fiscal/taxa-da-venda?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('atual.taxa', '0.0163')->assertJsonPath('atual.quem_paga_padrao', 'comprador')->assertJsonPath('proximas', []);
    }
}
