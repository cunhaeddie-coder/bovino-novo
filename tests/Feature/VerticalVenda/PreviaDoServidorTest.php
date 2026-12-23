<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\ConfiguracaoFiscalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * E5-A4.07 (INV-020, DQ10): a prévia do servidor da Nova venda e da Corrigir venda é igual à venda gravada, com taxa diferente
 * de zero, e não grava nada.
 */
class PreviaDoServidorTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $dono;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 15:00:00');
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda São João'])->id;
        $this->dono = Usuario::create(['nome' => 'Ana Ribeiro'])->id;
        Papel::create(['usuario_id' => $this->dono, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::findOrFail($this->dono)->createToken('teste')->plainTextToken;
        app(ConfiguracaoFiscalService::class)->definirTaxa($this->dono, $this->fazenda, 0.0163, '2027-01-01', 'comprador', 't1');
    }

    private function animal(float $custo): int
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'custo_aquisicao' => $custo, 'status' => 'ativo'])->id;
    }

    /** @return array<string, array{0: ?string}> */
    public static function quemPaga(): array
    {
        return ['o padrão' => [null], 'o comprador' => ['comprador'], 'eu' => ['vendedor']];
    }

    #[DataProvider('quemPaga')]
    public function test_a_previa_e_igual_ao_gravado_na_nova_venda_e_na_correcao(?string $quemPaga): void
    {
        $animais = [$this->animal(1234.56), $this->animal(2345.67)];
        $pedido = ['fazenda_id' => $this->fazenda, 'animal_ids' => $animais, 'valor_bruto' => 12345.67, 'data_venda' => '2027-02-15 10:00:00']
            + array_filter(['quem_paga_imposto' => $quemPaga]);

        $previa = $this->withToken($this->token)->postJson('/api/vendas/previa', $pedido)->assertOk()->json('previa');

        $this->assertSame(0, Venda::count(), 'a prévia não grava');
        $this->assertSame(2, Animal::where('status', 'ativo')->count());
        $this->assertSame('201.23', $previa['imposto']);
        $this->assertSame('0.0163', $previa['taxa']);

        $venda = $this->withToken($this->token)->postJson('/api/vendas', $pedido + ['chave_idempotencia' => 'v1'])->assertCreated()->json('venda');
        $this->assertIgual($previa, $venda);

        $correcao = ['novos_animal_ids' => [$animais[1]], 'novo_valor_bruto' => 9876.54] + array_filter(['quem_paga_imposto' => $quemPaga]);
        $previaDaCorrecao = $this->withToken($this->token)->postJson("/api/vendas/{$venda['id']}/corrigir/previa", $correcao)->assertOk()->json('previa');

        $this->assertSame(1, Venda::count(), 'a prévia da correção não grava');
        $this->assertSame('2345.67', $previaDaCorrecao['custo']);
        $gravada = $this->withToken($this->token)->postJson("/api/vendas/{$venda['id']}/corrigir", $correcao + ['chave_idempotencia' => 'c1'])->assertOk()->json('venda');
        $this->assertIgual($previaDaCorrecao, $gravada);

        $this->withToken($this->token)->getJson("/api/vendas/{$gravada['id']}?fazenda_id={$this->fazenda}")->assertOk()
            ->assertJsonPath('venda.quem_paga_imposto', $previaDaCorrecao['quem_paga_imposto'])
            ->assertJsonPath('venda.valor_a_receber', $previaDaCorrecao['valor_a_receber']);
    }

    public function test_a_previa_recusa_como_o_registrar(): void
    {
        $this->withToken($this->token)->postJson('/api/vendas/previa', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$this->animal(900)], 'valor_bruto' => 3000, 'data_venda' => '2027-03-11 10:00:00',
        ])->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
    }

    private function assertIgual(array $previa, array $venda): void
    {
        $this->assertSame($previa['custo'], $venda['cpv']);
        $this->assertSame($previa['imposto'], $venda['deducao_fiscal']);
        $this->assertSame($previa['receita_liquida'], $venda['receita_liquida']);
        $this->assertSame($previa['fiscal_e_premissa'], $venda['fiscal_e_premissa']);
        $this->assertSame($previa['quem_paga_imposto'], $venda['quem_paga_imposto']);
        $this->assertSame($previa['valor_a_receber'], number_format((float) ObrigacaoFinanceira::where('venda_id', $venda['id'])->sole()->valor, 2, '.', ''));
    }
}
