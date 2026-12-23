<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Conta;
use App\Models\Desfazer;
use App\Models\Lancamento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalCarteira\Concerns\MontaCarteira;
use Tests\TestCase;

/** DQ12 e DL1: o desfazer pelo lançamento contrário, uma vez só, e o saldo de abertura que se informa de novo. */
class DesfazerLancamentoTest extends TestCase
{
    use MontaCarteira, RefreshDatabase;

    private int $banco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->montar();
        $this->banco = $this->criarConta('Banco do Brasil', 80000, '2027-02-01')->assertCreated()->json('conta.id');
    }

    public function test_desfazer_grava_o_contrario_no_mesmo_dia_e_o_original_fica_riscado(): void
    {
        $retirada = $this->lancar($this->banco, 'saida', 1230, '2027-02-20', 'Retirada para casa')->json('lancamento.id');

        $this->desfazer($retirada)->assertCreated()->assertJsonPath('conta.saldo', '80000.00')
            ->assertJsonPath('lancamento.desfeito.por', 'Ana Ribeiro')->assertJsonPath('lancamento.desfeito.em', '2027-02-28')
            ->assertJsonPath('lancamento.pode_desfazer', false);

        $contrario = Lancamento::where('desfaz_lancamento_id', $retirada)->sole();
        $this->assertSame(['entrada', '1230.00', $this->banco, 'desfeito'], [$contrario->tipo, $contrario->valor, $contrario->conta_id, $contrario->origem]);
        $this->assertSame('2027-02-20', $contrario->data_lancamento->toDateString());
        $this->assertSame('1230.00', Lancamento::findOrFail($retirada)->valor);
        $this->assertSame(['Retirada para casa', 'Saldo de abertura'], array_column($this->aberta($this->banco)->json('lancamentos'), 'descricao'));
        $this->assertSame(1, Desfazer::where('tipo', 'lancamento_carteira')->count());
    }

    public function test_desfazer_duas_vezes_da_uma_vez_so(): void
    {
        $tarifa = $this->lancar($this->banco, 'saida', 45, '2027-02-05', 'Tarifa do banco')->json('lancamento.id');

        $this->desfazer($tarifa, 'desfaz-1')->assertCreated();
        $this->desfazer($tarifa, 'desfaz-1')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->desfazer($tarifa, 'desfaz-2')->assertStatus(422)->assertJsonPath('mensagem', 'Este lançamento já foi desfeito em 28/02/2027.');

        $this->assertSame(3, Lancamento::count());
        $this->aberta($this->banco)->assertJsonPath('conta.saldo', '80000.00');
    }

    public function test_o_contrario_nao_se_desfaz_e_o_que_veio_do_financeiro_manda_abrir_o_negocio(): void
    {
        $tarifa = $this->lancar($this->banco, 'saida', 45, '2027-02-05', 'Tarifa do banco')->json('lancamento.id');
        $this->desfazer($tarifa);
        $this->desfazer(Lancamento::where('origem', 'desfeito')->value('id'))->assertStatus(422)->assertJsonPath('codigo', 'fazenda_nao_encontrada');

        $this->vender(38400, '2027-02-14');
        $daVenda = Lancamento::where('origem', 'automatico')->sole();
        $this->desfazer($daVenda->id)->assertStatus(422)
            ->assertJsonPath('mensagem', 'Este veio do Financeiro. Para desfazer, abra a venda, a compra ou a conta paga.')
            ->assertJsonPath('fato.tipo', 'venda')->assertJsonPath('fato.data', '2027-02-14');
        $this->assertSame(0, Lancamento::where('desfaz_lancamento_id', $daVenda->id)->count());
    }

    public function test_o_saldo_de_abertura_se_desfaz_e_se_informa_de_novo(): void
    {
        $abertura = Lancamento::where('origem', 'abertura')->value('id');
        $this->lancar($this->banco, 'saida', 45, '2027-02-05', 'Tarifa do banco');
        $informar = fn (float $saldo, string $dia, string $chave) => $this->como($this->ana)->postJson("/api/carteira/contas/{$this->banco}/saldo-de-abertura", [
            'saldo_abertura' => $saldo, 'data_saldo' => $dia, 'chave_idempotencia' => $chave,
        ]);

        $informar(90000, '2027-02-01', 'novo-0')->assertStatus(422)->assertJsonPath('mensagem', 'Esta conta começa em 01/02/2027.');

        $this->desfazer($abertura)->assertCreated()->assertJsonPath('conta.abertura', null)->assertJsonPath('conta.saldo', '-45.00');
        $this->assertNull(Conta::findOrFail($this->banco)->aberta_em);

        $informar(75000.50, '2027-02-03', 'novo-1')->assertCreated()->assertJsonPath('conta.saldo', '74955.50')->assertJsonPath('conta.abertura.data', '2027-02-03');
        $informar(75000.50, '2027-02-03', 'novo-1')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->assertSame('2027-02-03', substr(Conta::findOrFail($this->banco)->aberta_em, 0, 10));
        $this->assertSame(1, Lancamento::where('origem', 'abertura')->where('valor', 75000.50)->count());
    }

    public function test_o_novo_saldo_de_abertura_nao_passa_do_primeiro_lancamento_que_vale(): void
    {
        $abertura = Lancamento::where('origem', 'abertura')->value('id');
        $engano = $this->lancar($this->banco, 'saida', 12.30, '2027-02-04', 'Engano')->json('lancamento.id');
        $this->lancar($this->banco, 'entrada', 260, '2027-02-15', 'Devolução');
        $this->lancar($this->banco, 'saida', 45, '2027-02-10', 'Tarifa do banco');
        $this->desfazer($engano)->assertCreated();
        $this->desfazer($abertura)->assertCreated();
        $informar = fn (string $dia, string $chave) => $this->como($this->ana)->postJson("/api/carteira/contas/{$this->banco}/saldo-de-abertura", [
            'saldo_abertura' => 70000.40, 'data_saldo' => $dia, 'chave_idempotencia' => $chave,
        ]);

        $informar('2027-02-11', 'n-1')->assertStatus(422)->assertJsonPath('mensagem', 'Já há lançamentos antes desta data. Escolha uma data até 10/02/2027.');
        $this->assertNull(Conta::findOrFail($this->banco)->aberta_em);
        $this->aberta($this->banco)->assertJsonPath('conta.saldo', '215.00');

        // O dia do primeiro que vale passa; o desfeito, do dia 4, não segura.
        $informar('2027-02-10', 'n-2')->assertCreated()->assertJsonPath('conta.saldo', '70215.40');
    }

    public function test_o_gerente_nao_desfaz(): void
    {
        $tarifa = $this->lancar($this->banco, 'saida', 45, '2027-02-05', 'Tarifa do banco')->json('lancamento.id');

        $this->como($this->gerente)->postJson("/api/lancamentos/{$tarifa}/desfazer", ['chave_idempotencia' => 'g-1'])
            ->assertStatus(422)->assertJsonPath('codigo', 'fazenda_nao_encontrada');
        $this->assertSame(0, Desfazer::count());
    }
}
