<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\FormaPagamentoHistorico;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\Desfazer\DesfazerCompraService;
use App\Services\FormaPagamentoService;
use App\Support\HojeDaFazenda;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * A6 (conferência de 30/11/2026), DA9: a edição da parcela não aceita valor
 * zero ou negativo, e a soma em reais conta a arroba já liquidada pelo valor
 * liquidado (sonda S5c); a arroba pendente entra como zero.
 */
class EdicaoParcelaTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $u = app(AuthService::class)->registrar('José', 'jose@x.com', null, 'senha123');
        $this->usuario = $u->id;
        Papel::create(['usuario_id' => $u->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function obrigacao(float $valor): ObrigacaoFinanceira
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
        $compra = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $fornecedor,
            'chave_idempotencia' => 'c-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => $valor,
        ]);

        return ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $compra->id, 'direcao' => 'a_pagar', 'valor' => $valor]);
    }

    private function parcela(ObrigacaoFinanceira $o, float $valor, string $unidade = 'dinheiro', array $extra = []): FormaPagamento
    {
        return FormaPagamento::create(array_merge([
            'obrigacao_financeira_id' => $o->id, 'nome' => 'parcela', 'unidade' => $unidade,
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ], $extra));
    }

    private function arrobaLiquidada(ObrigacaoFinanceira $o, float $arrobas, float $cotacao): FormaPagamento
    {
        return $this->parcela($o, $arrobas, 'arroba', [
            'pago_em' => '2026-01-20', 'cotacao_arroba_na_liquidacao' => $cotacao, 'valor_liquidado_reais' => round($arrobas * $cotacao, 2),
        ]);
    }

    public function test_editar_para_zero_e_para_negativo_e_recusado_na_rota(): void
    {
        $forma = $this->parcela($this->obrigacao(1000), 1000);

        foreach ([0, -500, -0.01] as $valor) {
            $this->withHeader('Authorization', "Bearer {$this->token}")
                ->putJson("/api/formas-pagamento/{$forma->id}", ['valor' => $valor])->assertStatus(422);
        }

        $this->assertEqualsWithDelta(1000.00, (float) $forma->fresh()->valor, 0.001);
        $this->assertSame(0, FormaPagamentoHistorico::count());
    }

    public function test_editar_para_zero_e_para_negativo_e_recusado_no_servico(): void
    {
        $forma = $this->parcela($this->obrigacao(1000), 1000);

        foreach ([0, -500.00] as $valor) {
            $this->assertThrows(
                fn () => app(FormaPagamentoService::class)->editar($this->usuario, $forma->id, ['valor' => $valor]),
                DomainException::class
            );
        }

        $this->assertEqualsWithDelta(1000.00, (float) $forma->fresh()->valor, 0.001);
        $this->assertSame(0, FormaPagamentoHistorico::count());
        $this->assertSame(1, FormaPagamento::count(), 'nenhuma diferença foi criada');
    }

    public function test_criar_parcela_com_valor_zero_ou_negativo_e_recusado_pelo_modelo(): void
    {
        $o = $this->obrigacao(1000);

        $this->assertThrows(fn () => $this->parcela($o, 0), LogicException::class);
        $this->assertThrows(fn () => $this->parcela($o, -10), LogicException::class);
        $this->assertSame(0, FormaPagamento::count());
    }

    public function test_editar_para_zero_direto_no_modelo_e_recusado(): void
    {
        $forma = $this->parcela($this->obrigacao(1000), 1000);

        $this->assertThrows(fn () => $forma->update(['valor' => 0]), LogicException::class);
        $this->assertEqualsWithDelta(1000.00, (float) $forma->fresh()->valor, 0.001);
    }

    public function test_editar_parcela_cancelada_por_compra_desfeita_e_recusado_e_nada_se_grava(): void
    {
        $o = $this->obrigacao(3210.55);
        $parcela = $this->parcela($o, 3210.55);
        app(DesfazerCompraService::class)->desfazer($this->usuario, $this->fazenda, $o->compra_id, 'desf-compra-edicao');
        $cancelada = $parcela->fresh();
        $this->assertNotNull($cancelada->cancelada_em);
        // O dia no horário da fazenda, como a frase (a CI roda também com o relógio às 23h30 de Brasília).
        $dia = CarbonImmutable::createFromFormat('!Y-m-d', HojeDaFazenda::de($this->fazenda)->diaDe($cancelada->cancelada_em))->format('d/m/Y');
        $historicos = FormaPagamentoHistorico::count();
        $total = FormaPagamento::count();

        $this->assertThrows(
            fn () => app(FormaPagamentoService::class)->editar($this->usuario, $parcela->id, ['valor' => 1234.56]),
            DomainException::class,
            "Esta parcela foi cancelada em {$dia} e não se edita."
        );
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/formas-pagamento/{$parcela->id}", ['valor' => 1234.56, 'nome' => 'outro'])
            ->assertStatus(422)->assertJsonFragment(["Esta parcela foi cancelada em {$dia} e não se edita."]);

        $this->assertEqualsWithDelta(3210.55, (float) $parcela->fresh()->valor, 0.001);
        $this->assertSame('parcela', $parcela->fresh()->nome);
        $this->assertSame($historicos, FormaPagamentoHistorico::count());
        $this->assertSame($total, FormaPagamento::count());
    }

    public function test_a_soma_conta_a_arroba_liquidada_em_reais(): void
    {
        // S5c: 10 @ a R$ 30 já liquidada = R$ 300; sobra R$ 700 de uma obrigação de R$ 1.000.
        $o = $this->obrigacao(1000);
        $this->arrobaLiquidada($o, 10, 30);
        $pendente = $this->parcela($o, 700);

        $this->assertThrows(
            fn () => app(FormaPagamentoService::class)->editar($this->usuario, $pendente->id, ['valor' => 980]),
            DomainException::class
        );
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->putJson("/api/formas-pagamento/{$pendente->id}", ['valor' => 980])->assertStatus(422);
        $this->assertEqualsWithDelta(700.00, (float) $pendente->fresh()->valor, 0.001);

        $editada = app(FormaPagamentoService::class)->editar($this->usuario, $pendente->id, ['valor' => 700.00, 'nome' => 'sem mudança de valor']);
        $this->assertEqualsWithDelta(700.00, (float) $editada->valor, 0.001);
        $this->assertSame(2, FormaPagamento::where('obrigacao_financeira_id', $o->id)->count());
    }

    public function test_a_soma_aceita_o_limite_exato_com_arroba_liquidada(): void
    {
        $o = $this->obrigacao(1000);
        $this->arrobaLiquidada($o, 10, 30);
        $pendente = $this->parcela($o, 500);

        $editada = app(FormaPagamentoService::class)->editar($this->usuario, $pendente->id, ['valor' => 700.00]);

        $this->assertEqualsWithDelta(700.00, (float) $editada->valor, 0.001);
    }

    public function test_arroba_pendente_entra_na_soma_como_zero(): void
    {
        $o = $this->obrigacao(1000);
        $this->parcela($o, 12, 'arroba');
        $dinheiro = $this->parcela($o, 400);

        $editada = app(FormaPagamentoService::class)->editar($this->usuario, $dinheiro->id, ['valor' => 1000.00]);

        $this->assertEqualsWithDelta(1000.00, (float) $editada->valor, 0.001, 'a arroba pendente não conta, nem como 12 reais');
        $this->assertThrows(
            fn () => app(FormaPagamentoService::class)->editar($this->usuario, $dinheiro->id, ['valor' => 1000.01]),
            DomainException::class
        );
    }

    public function test_editar_para_menos_cria_a_diferenca_dentro_da_mesma_operacao(): void
    {
        $o = $this->obrigacao(1000);
        $a = $this->parcela($o, 600);
        $this->parcela($o, 400);

        app(FormaPagamentoService::class)->editar($this->usuario, $a->id, ['valor' => 450.00]);

        $diferenca = FormaPagamento::where('obrigacao_financeira_id', $o->id)->where('nome', 'like', 'Diferença%')->sole();
        $this->assertEqualsWithDelta(150.00, (float) $diferenca->valor, 0.001);
    }

    public function test_editar_forma_ja_paga_continua_recusado(): void
    {
        $o = $this->obrigacao(1000);
        $paga = $this->parcela($o, 1000, 'dinheiro', ['pago_em' => '2026-01-20', 'valor_liquidado_reais' => 1000]);

        $this->assertThrows(
            fn () => app(FormaPagamentoService::class)->editar($this->usuario, $paga->id, ['valor' => 900]),
            DomainException::class
        );
    }
}
