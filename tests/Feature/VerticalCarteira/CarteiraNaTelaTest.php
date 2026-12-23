<?php

namespace Tests\Feature\VerticalCarteira;

use App\Models\Conta;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Lancamento;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\CompraService;
use App\Services\Desfazer\DesfazerPagamentoService;
use App\Services\FormaPagamentoService;
use App\Services\LancamentoService;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalCarteira\Concerns\MontaCarteira;
use Tests\TestCase;

/** As telas da Carteira pela API (CA1, CA2, DQ12): as leituras, a conta nova, o lançamento à mão e a linha "com animal". */
class CarteiraNaTelaTest extends TestCase
{
    use MontaCarteira, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->montar();
    }

    public function test_o_exemplo_da_ca1_fecha_as_duas_contas_e_o_total(): void
    {
        $banco = $this->criarConta('Banco do Brasil', 80000, '2027-02-01')->assertCreated()->json('conta');
        $this->assertSame('80000.00', $banco['saldo']);
        $this->assertSame('2027-02-01', $banco['abertura']['data']);
        $this->assertFalse($banco['abertura']['no_vermelho']);

        $this->vender(38400, '2027-02-14');
        app(CompraService::class)->registrar($this->ana->id, $this->fazendaId, $this->fornecedor(), [6000.0], '2027-02-26', $this->chave());
        app(OutboxService::class)->processarPendentes();
        $this->lancar($banco['id'], 'saida', 45, '2027-02-05', 'Tarifa do banco')->assertCreated()->assertJsonPath('conta.saldo', '79955.00');
        $this->lancar($banco['id'], 'saida', 5000, '2027-02-20', 'Retirada para casa')->assertCreated()
            ->assertJsonPath('lancamento.lancado_por', 'Ana Ribeiro')->assertJsonPath('lancamento.pode_desfazer', true);

        $carteira = $this->carteira()->assertOk()->assertJsonPath('total', '107355.00')->assertJsonPath('hoje', '2027-02-28')
            ->assertJsonPath('titular.documento', '529.982.247-25')->json();
        $this->assertSame([['Conta Bovino', '32400.00'], ['Banco do Brasil', '74955.00']], array_map(fn ($c) => [$c['nome'], $c['saldo']], $carteira['contas']));

        $linhas = $this->aberta($banco['id'])->assertOk()->json('lancamentos');
        $this->assertSame(['Retirada para casa', 'Tarifa do banco', 'Saldo de abertura'], array_column($linhas, 'descricao'));

        $daBovino = $this->aberta($carteira['contas'][0]['id'])->json('lancamentos');
        $this->assertSame(['compra', 'venda'], array_map(fn ($l) => $l['negocio']['tipo'], $daBovino));
        $this->assertSame('Sr. Antônio', $daBovino[0]['negocio']['outra_parte']);
        $this->assertFalse($daBovino[0]['pode_desfazer']);
    }

    public function test_antes_do_primeiro_lancamento_a_conta_bovino_aparece_zerada_e_nao_nasce(): void
    {
        $this->como($this->ana)->getJson("/api/carteira?fazenda_id={$this->fazendaId}")->assertOk()
            ->assertJsonPath('total', '0.00')->assertJsonPath('contas.0.id', null)->assertJsonPath('contas.0.saldo', '0.00')
            ->assertJsonPath('titular.id', $this->titularId);
        $this->assertSame(0, Conta::count());
    }

    public function test_trocar_lista_os_titulares_da_dona_e_cada_um_soma_o_seu(): void
    {
        $outro = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj'])->id;
        $segunda = Fazenda::create(['nome' => 'Fazenda Cachoeira', 'estado' => 'MT', 'titular_id' => $outro])->id;
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $segunda, 'papel' => 'dono']);
        $this->criarConta('Cofre', 310.25, '2027-02-02')->assertCreated();

        $this->como($this->ana)->getJson("/api/carteira?titular_id={$outro}")->assertOk()->assertJsonPath('total', '0.00')
            ->assertJsonPath('titulares.0.id', $this->titularId)->assertJsonPath('titulares.1.id', $outro);
        $this->carteira()->assertJsonPath('total', '310.25');
    }

    public function test_a_conta_que_comeca_no_vermelho_e_a_que_comeca_em_zero(): void
    {
        $this->criarConta('Cheque especial', -3200, '2027-02-01')->assertCreated()
            ->assertJsonPath('conta.saldo', '-3200.00')->assertJsonPath('conta.abertura.valor', '-3200.00')->assertJsonPath('conta.abertura.no_vermelho', true);
        $this->criarConta('Maquininha', 0, '2027-02-03')->assertCreated()->assertJsonPath('conta.saldo', '0.00');
        $this->carteira()->assertJsonPath('total', '-3200.00');
    }

    public function test_as_recusas_da_conta_nova(): void
    {
        $this->criarConta('Banco do Brasil', 80000, '2027-02-01', 'conta-1')->assertCreated();
        $this->criarConta('Banco do Brasil', 80000, '2027-02-01', 'conta-1')->assertOk()->assertJsonPath('reenvio_detectado', true);

        $this->criarConta(' banco do brasil ', 15.10, '2027-02-02')->assertStatus(422)->assertJsonPath('mensagem', 'Já existe uma conta com este nome.');
        $this->criarConta('Conta Bovino', 15.20, '2027-02-02')->assertStatus(422)->assertJsonPath('mensagem', 'Já existe uma conta com este nome.');
        $this->criarConta('Cofre', 15.30, '2027-03-01')->assertStatus(422)->assertJsonPath('mensagem', 'A data do saldo não pode ser depois de hoje.');
        $this->como($this->ana)->postJson('/api/carteira/contas', ['titular_id' => $this->titularId, 'data_saldo' => '2027-02-01', 'chave_idempotencia' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['nome' => 'Escreva o nome da conta.', 'saldo_abertura' => 'Escreva o saldo de abertura. Pode ser zero.']);

        $this->assertSame(1, Conta::count());
        $this->assertSame(1, Lancamento::count());
    }

    public function test_as_recusas_do_lancamento_a_mao_e_o_reenvio(): void
    {
        $banco = $this->criarConta('Banco do Brasil', 80000, '2027-02-01')->json('conta.id');
        $this->vender(900, '2027-02-10');
        $bovino = Conta::where('tipo', 'bovino')->value('id');

        $this->lancar($bovino, 'entrada', 120, '2027-02-10', 'x')->assertStatus(422)->assertJsonPath('mensagem', fn (string $m) => str_contains($m, 'bovino'));
        $this->lancar($banco, 'saida', 45, '2027-01-28', 'Tarifa')->assertStatus(422)
            ->assertJsonPath('mensagem', 'Esta conta começa em 01/02/2027. O que aconteceu antes já está no saldo de abertura.');
        $this->lancar($banco, 'saida', 45, '2027-03-01', 'Tarifa')->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');
        $this->lancar($banco, 'saida', 45.555, '2027-02-05', 'Tarifa')->assertStatus(422)->assertJsonPath('mensagem', 'Valor maior que zero, com até 2 casas.');
        $this->lancar($banco, 'saida', 0, '2027-02-05', 'Tarifa')->assertStatus(422)->assertJsonPath('mensagem', 'Valor maior que zero, com até 2 casas.');
        $this->lancar($banco, 'troca', 45, '2027-02-05', 'Tarifa')->assertStatus(422)->assertJsonValidationErrors(['tipo' => 'Diga se entrou ou saiu.']);

        $this->lancar($banco, 'saida', 1230, '2027-02-05', 'Retirada', 'lanc-1')->assertCreated();
        $this->lancar($banco, 'saida', 1230, '2027-02-05', 'Retirada', 'lanc-1')->assertOk()->assertJsonPath('reenvio_detectado', true);
        $this->assertSame(1, Lancamento::where('origem', 'manual')->count());
        $this->aberta($banco)->assertJsonPath('conta.saldo', '78770.00');
    }

    public function test_a_conta_bovino_nao_recebe_saldo_de_abertura_nem_muda_de_nome(): void
    {
        $this->vender(900, '2027-02-10');
        $bovino = Conta::where('tipo', 'bovino')->value('id');

        $this->como($this->ana)->postJson("/api/carteira/contas/{$bovino}/saldo-de-abertura", ['saldo_abertura' => 70.35, 'data_saldo' => '2027-02-02', 'chave_idempotencia' => 'x'])
            ->assertStatus(422)->assertJsonPath('mensagem', LancamentoService::BOVINO_NAO_ACEITA);
        $this->como($this->ana)->putJson("/api/carteira/contas/{$bovino}", ['nome' => 'Minha'])->assertStatus(422);

        $this->assertSame('Conta Bovino', Conta::findOrFail($bovino)->nome);
        $this->assertSame(0, Lancamento::where('origem', 'abertura')->count());
        $this->aberta($bovino)->assertJsonPath('conta.saldo', '900.00');
    }

    public function test_so_o_dono_do_titular_ve_e_mexe(): void
    {
        $banco = $this->criarConta('Banco do Brasil', 80000, '2027-02-01')->json('conta.id');
        $fora = Usuario::create(['nome' => 'Davi', 'email' => 'davi@tela.test']);
        $recusa = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

        foreach ([$this->gerente, $fora] as $pessoa) {
            $this->como($pessoa)->getJson("/api/carteira?titular_id={$this->titularId}")->assertStatus(422)->assertExactJson($recusa);
            $this->como($pessoa)->getJson("/api/carteira/contas/{$banco}")->assertStatus(422)->assertExactJson($recusa);
            $this->como($pessoa)->getJson('/api/carteira/contas/987654')->assertStatus(422)->assertExactJson($recusa);
            $this->como($pessoa)->putJson("/api/carteira/contas/{$banco}", ['nome' => 'Minha'])->assertStatus(422)->assertExactJson($recusa);
            $this->como($pessoa)->postJson("/api/carteira/contas/{$banco}/saldo-de-abertura", ['saldo_abertura' => 7, 'data_saldo' => '2027-02-02', 'chave_idempotencia' => 'x'])
                ->assertStatus(422)->assertExactJson($recusa);
        }
        $this->assertSame('Banco do Brasil', Conta::findOrFail($banco)->nome);
    }

    public function test_a_fazenda_sem_titular_nao_alimenta_a_carteira_nem_depois(): void
    {
        $piloto = Fazenda::create(['nome' => 'Fazenda Piloto', 'estado' => 'GO'])->id;
        Papel::create(['usuario_id' => $this->ana->id, 'fazenda_id' => $piloto, 'papel' => 'dono']);
        app(CompraService::class)->registrar($this->ana->id, $piloto, Fornecedor::create(['nome' => 'Vizinho', 'fazenda_dona_id' => $piloto])->id, [2750.0], '2027-02-10', $this->chave());
        app(OutboxService::class)->processarPendentes();

        $this->como($this->ana)->getJson("/api/carteira?fazenda_id={$piloto}")->assertStatus(422)
            ->assertJsonPath('mensagem', 'Informe o titular da fazenda para usar a Carteira.');

        Fazenda::where('id', $piloto)->update(['titular_id' => $this->titularId]);
        app(OutboxService::class)->processarPendentes();
        $this->carteira()->assertJsonPath('total', '0.00');
        $this->assertSame(0, Lancamento::count());
    }

    public function test_mudar_o_nome_da_conta(): void
    {
        $banco = $this->criarConta('Banco do Brazil', 80000, '2027-02-01')->json('conta.id');
        $this->criarConta('Cofre', 45.90, '2027-02-02');

        $this->como($this->ana)->putJson("/api/carteira/contas/{$banco}", ['nome' => 'Cofre'])->assertStatus(422)
            ->assertJsonPath('mensagem', 'Já existe uma conta com este nome.');
        $this->como($this->ana)->putJson("/api/carteira/contas/{$banco}", ['nome' => 'Banco do Brasil'])->assertOk()
            ->assertJsonPath('conta.nome', 'Banco do Brasil')->assertJsonPath('conta.saldo', '80000.00');
    }

    public function test_o_pagamento_com_animal_e_uma_linha_so_e_a_diferenca_em_dinheiro_fica_a_parte(): void
    {
        app(CompraService::class)->registrar($this->ana->id, $this->fazendaId, $this->fornecedor(), [5000.0], '2027-02-10', $this->chave(), [
            ['nome' => 'Saldo', 'valor' => 5000.0, 'vencimento' => '2027-02-20', 'pago' => false],
        ]);
        $parcela = FormaPagamento::where('nome', 'Saldo')->value('id');
        $garrote = $this->animal(3900);
        app(FormaPagamentoService::class)->liquidar($this->ana->id, $parcela, $garrote, null, 'especie', 5600.0, 'dinheiro');
        app(OutboxService::class)->processarPendentes();

        $bovino = Conta::where('tipo', 'bovino')->value('id');
        $resposta = $this->aberta($bovino)->assertJsonPath('conta.saldo', '600.00');
        $linhas = $resposta->json('lancamentos');
        $this->assertCount(2, $linhas);
        $comAnimal = collect($linhas)->firstWhere('com_animal', '!=', null);
        $this->assertNull($comAnimal['tipo']);
        $this->assertSame('5000.00', $comAnimal['valor']);
        $this->assertSame($garrote, $comAnimal['com_animal']['animal_id']);
        $this->assertSame('compra', $comAnimal['negocio']['tipo']);
        $diferenca = collect($linhas)->firstWhere('com_animal', null);
        $this->assertSame(['entrada', '600.00'], [$diferenca['tipo'], $diferenca['valor']]);

        // Desfeito o pagamento, os contrários também vêm numa linha só, e o saldo zera.
        app(DesfazerPagamentoService::class)->desfazer($this->ana->id, $parcela, $this->chave());
        app(OutboxService::class)->processarPendentes();
        $depois = $this->aberta($bovino)->assertJsonPath('conta.saldo', '0.00')->json('lancamentos');
        $this->assertCount(2, collect($depois)->where('com_animal', '!=', null));
        $this->assertCount(4, $depois);
    }
}
