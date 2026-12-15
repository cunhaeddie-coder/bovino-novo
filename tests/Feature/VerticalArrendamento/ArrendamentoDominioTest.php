<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Arrendamento;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\ParcelaArrendamento;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\FormaPagamentoService;
use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teste de domínio do Vertical 12 (Arrendamento) — nasce de
 * VERTICAL-ARRENDAMENTO.md e SCHEMA-CONTRATO-ARRENDAMENTO.md. Reproduz
 * LAB-FA-020 (pasto de terceiro, R$45/cabeça/mês, 50 cabeças, 2 anos,
 * pagamento anual, deveria gerar 2 parcelas anuais, não mensais). Desde o
 * pacote 3 (PA2) as parcelas nascem com o contrato.
 */
class ArrendamentoDominioTest extends TestCase
{
    use RefreshDatabase;

    private ArrendamentoService $arrendamentos;

    private int $fazenda;

    private int $jose;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arrendamentos = app(ArrendamentoService::class);
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'Zé da Terra'])->id;
    }

    private function formas(Arrendamento $arrendamento)
    {
        return FormaPagamento::query()
            ->join('obrigacoes_financeiras', 'obrigacoes_financeiras.id', '=', 'formas_pagamento.obrigacao_financeira_id')
            ->join('parcelas_arrendamento', 'parcelas_arrendamento.id', '=', 'obrigacoes_financeiras.parcela_arrendamento_id')
            ->where('parcelas_arrendamento.arrendamento_id', $arrendamento->id)
            ->orderBy('parcelas_arrendamento.numero_parcela')
            ->select('formas_pagamento.*')
            ->get();
    }

    /** LAB-FA-020 — periodicidade anual gera parcelas anuais, não mensais; o valor de cada uma vem do pedido. */
    public function test_periodicidade_anual_gera_2_parcelas_anuais_com_o_valor_de_cada_uma(): void
    {
        $registro = $this->arrendamentos->registrar(
            $this->jose, $this->fazenda, $this->fornecedor, 27250.40, 'anual',
            '2026-01-01', '2027-12-31', 'arrendamento-1'
        );
        $this->assertFalse($registro['reenvio_detectado']);
        $arrendamento = $registro['arrendamento'];

        $this->assertSame(2, $arrendamento->numero_parcelas);
        $this->assertSame('27250.40', $arrendamento->valor_parcela);
        $this->assertSame('54500.80', $arrendamento->valor_total);
        $this->assertSame('2027-01-01', $arrendamento->primeiro_vencimento->toDateString());
        $this->assertSame(0, $arrendamento->parcelas_antes);

        $parcelas = ParcelaArrendamento::where('arrendamento_id', $arrendamento->id)->orderBy('numero_parcela')->get();
        $this->assertSame([1, 2], $parcelas->pluck('numero_parcela')->all());
        $this->assertSame(['27250.40', '27250.40'], $parcelas->pluck('valor')->all());

        $formas = $this->formas($arrendamento);
        $this->assertSame(['Parcela 1 de 2', 'Parcela 2 de 2'], $formas->pluck('nome')->all());
        $this->assertSame(['2027-01-01', '2028-01-01'], $formas->map(fn ($f) => $f->vencimento->toDateString())->all());
        $this->assertSame(HojeDaFazenda::de($this->fazenda)->data(), $formas[0]->data->toDateString());

        // Nenhum evento de parcela solta: o do contrato leva as duas (PA8).
        $this->assertSame(0, EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'parcela_arrendamento_gerada')->count());
        $evento = EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'arrendamento_registrado')->sole();
        $this->assertSame(2, $evento->payload['numero_parcelas']);
        $this->assertSame([1, 2], array_column($evento->payload['parcelas'], 'numero_parcela'));
        $this->assertSame($formas->pluck('id')->all(), array_column($evento->payload['parcelas'], 'forma_pagamento_id'));
    }

    /** Dois contratos de valores diferentes (R3): cada um com o seu total, ao centavo. */
    public function test_dois_contratos_de_valores_diferentes_nao_se_misturam(): void
    {
        $um = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 27000.00, 'anual', '2026-01-01', '2027-12-31', 'arr-um')['arrendamento'];
        $dois = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 31415.92, 'anual', '2026-01-01', '2027-12-31', 'arr-dois')['arrendamento'];

        $this->assertSame('54000.00', $um->valor_total);
        $this->assertSame('62831.84', $dois->valor_total);
        $this->assertSame(['27000.00', '27000.00'], $this->formas($um)->pluck('valor')->all());
        $this->assertSame(['31415.92', '31415.92'], $this->formas($dois)->pluck('valor')->all());
    }

    public function test_cada_parcela_gera_obrigacao_financeira_pendente_paga_pelo_mecanismo_ja_existente(): void
    {
        $registro = $this->arrendamentos->registrar(
            $this->jose, $this->fazenda, $this->fornecedor, 27000.00, 'anual',
            '2026-01-01', '2027-12-31', 'arrendamento-2'
        );
        $parcela = $registro['arrendamento']->parcelas()->where('numero_parcela', 1)->sole();

        $obrigacao = ObrigacaoFinanceira::where('parcela_arrendamento_id', $parcela->id)->first();
        $this->assertNotNull($obrigacao, 'parcela_gera_obrigacao_financeira_real_diferente_do_atual');
        $this->assertSame('a_pagar', $obrigacao->direcao);
        $this->assertSame('pendente', $obrigacao->status);

        $forma = FormaPagamento::where('obrigacao_financeira_id', $obrigacao->id)->first();
        $this->assertNotNull($forma);
        $this->assertNull($forma->pago_em);

        $liquidacao = app(FormaPagamentoService::class)->liquidar($this->jose, $forma->id);
        $this->assertNotNull($liquidacao['forma_pagamento']->pago_em);
        $this->assertSame('pago', $obrigacao->fresh()->status);
    }

    /** O mensal de 12 meses: o fim na véspera do aniversário fecha o 12. */
    public function test_mensal_de_um_ano_na_vespera_gera_12_parcelas_com_vencimento_sem_estouro(): void
    {
        $arrendamento = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 1040.50, 'mensal', '2026-01-31', '2027-01-30', 'arr-31', '2026-02-28')['arrendamento'];

        $formas = $this->formas($arrendamento);
        $this->assertCount(12, $formas);
        $this->assertSame('Parcela 12 de 12', $formas[11]->nome);
        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], $formas->take(3)->map(fn ($f) => $f->vencimento->toDateString())->all());
        $this->assertSame('12486.00', $arrendamento->valor_total);
    }

    /** O pagas-antes (PA5): essas parcelas não ganham linha nenhuma, e o total continua sendo o do contrato inteiro. */
    public function test_parcelas_pagas_antes_do_bovino_nao_ganham_linha_nenhuma(): void
    {
        // O contrato começou há 3 meses cheios: 3 parcelas já venceram.
        $hoje = HojeDaFazenda::de($this->fazenda)->dia();
        $inicio = $hoje->copy()->subMonthsNoOverflow(3)->subDay()->toDateString();
        $fim = $hoje->copy()->subMonthsNoOverflow(3)->subDay()->addMonthsNoOverflow(12)->subDay()->toDateString();

        $arrendamento = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 2250.00, 'mensal', $inicio, $fim, 'arr-antes', null, 2)['arrendamento'];

        $this->assertSame(2, $arrendamento->parcelas_antes);
        $this->assertSame(12, $arrendamento->numero_parcelas);
        $this->assertSame('27000.00', $arrendamento->valor_total);
        $parcelas = $arrendamento->parcelas()->orderBy('numero_parcela')->get();
        $this->assertCount(10, $parcelas);
        $this->assertSame(3, $parcelas->first()->numero_parcela);
        $this->assertSame(12, $parcelas->last()->numero_parcela);
        $this->assertSame(10, ObrigacaoFinanceira::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame('Parcela 3 de 12', $this->formas($arrendamento)->first()->nome);
    }

    public function test_parcelas_antes_acima_das_vencidas_e_recusado_sem_efeito(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Nenhuma parcela venceu até hoje: não há parcela paga antes do Bovino.');

        try {
            $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 2250.00, 'mensal', '2030-01-01', '2030-12-31', 'arr-antes-demais', null, 1);
        } finally {
            $this->assertSame(0, Arrendamento::count());
            $this->assertSame(0, ParcelaArrendamento::count());
            $this->assertSame(0, EventoDominio::count());
        }
    }

    public function test_reenvio_do_registro_e_idempotente_e_nao_duplica_as_parcelas(): void
    {
        $primeiro = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 27000.00, 'anual', '2026-01-01', '2027-12-31', 'arrendamento-mesma-chave');
        $segundo = $this->arrendamentos->registrar($this->jose, $this->fazenda, $this->fornecedor, 27000.00, 'anual', '2026-01-01', '2027-12-31', 'arrendamento-mesma-chave');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['arrendamento']->id, $segundo['arrendamento']->id);
        $this->assertSame(2, ParcelaArrendamento::count());
        $this->assertSame(2, ObrigacaoFinanceira::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'arrendamento_registrado')->count());
    }
}
