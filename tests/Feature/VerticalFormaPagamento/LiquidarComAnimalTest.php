<?php

namespace Tests\Feature\VerticalFormaPagamento;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\Lote;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A5 (conferência de 30/11/2026), regra do produtor "quem paga escolhe"
 * (DECISOES-ABERTAS #16 e #17; SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §11).
 * Conta a pagar liquidada com animal = venda do animal pelo valor da parcela.
 * Conta a receber liquidada com animal = compra do animal, com o fornecedor
 * genérico "Animal recebido em pagamento". Nenhuma rota cria conta a receber
 * pendente hoje, então ela nasce direto no banco de teste.
 */
class LiquidarComAnimalTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0:int,1:int,2:string} fazenda, usuario, token */
    private function fazendaComDono(string $email): array
    {
        $fazenda = Fazenda::create(['nome' => "Fazenda {$email}"]);
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $fazenda->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $usuario = app(AuthService::class)->registrar('Dono', $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return [$fazenda->id, $usuario->id, $token];
    }

    private function formaPendente(int $fazenda, string $direcao, float $valor, string $unidade = 'dinheiro'): FormaPagamento
    {
        if ($direcao === 'a_pagar') {
            $fornecedor = Fornecedor::create(['nome' => 'Marília '.uniqid()])->id;
            $origem = Compra::create([
                'fazenda_id' => $fazenda, 'fornecedor_id' => $fornecedor,
                'chave_idempotencia' => 'compra-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => 90000,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'compra_id' => $origem->id, 'direcao' => 'a_pagar', 'valor' => 90000]);
        } else {
            $origem = Venda::create([
                'fazenda_id' => $fazenda, 'chave_idempotencia' => 'venda-'.uniqid(), 'animal_ids' => [],
                'data_venda' => '2026-01-01 10:00:00', 'valor_bruto' => 90000, 'cpv' => 0, 'deducao_fiscal' => 0,
                'fiscal_e_premissa' => true, 'receita_liquida' => 90000,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $fazenda, 'venda_id' => $origem->id, 'direcao' => 'a_receber', 'valor' => 90000]);
        }

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => $unidade,
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
    }

    private function liquidar(string $token, int $formaId, array $corpo)
    {
        return $this->como($token)->postJson("/api/formas-pagamento/{$formaId}/liquidar", $corpo);
    }

    // Duas fazendas no mesmo teste: o guard guarda o usuário da requisição anterior.
    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    public function test_pagar_conta_a_pagar_com_animal_avulso_vende_o_animal_pelo_valor_da_parcela(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();

        $forma->refresh();
        $this->assertSame('especie', $forma->meio_liquidacao);
        $this->assertSame($animal->id, $forma->animal_id);
        $this->assertNotNull($forma->pago_em);
        $this->assertSame('vendido', $animal->fresh()->status);

        $venda = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();
        $this->assertSame($fazenda, $venda->fazenda_id);
        $this->assertEqualsWithDelta(2750.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(1900.00, (float) $venda->cpv, 0.001);
        $this->assertEquals([$animal->id], $venda->animais()->pluck('animais.id')->all());
        $this->assertSame(1, LancamentoFiscal::where('venda_id', $venda->id)->count());
        $this->assertEqualsWithDelta(
            2750.00 - 1900.00 - (float) $venda->deducao_fiscal,
            (float) $venda->receita_liquida,
            0.001
        );
    }

    public function test_pagar_com_animal_de_lote_vende_pelo_custo_do_animal_e_nao_mexe_no_lote(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $lote = Lote::create(['fazenda_id' => $fazenda, 'nome' => 'Lote de teste']);
        $animais = collect([1850.00, 1100.00, 2150.00])->map(fn ($custo) => Animal::create(['fazenda_id' => $fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => $custo, 'status' => 'ativo']));
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2200);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animais[0]->id])->assertOk();

        $venda = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();
        $this->assertEqualsWithDelta(1850.00, (float) $venda->cpv, 0.001, 'o animal sai com o custo dele, nao a media do lote');
        $this->assertEqualsWithDelta(2200.00, (float) $venda->valor_bruto, 0.001);
        $this->assertSame(2, $lote->animais()->where('status', 'ativo')->count());
        $this->assertEqualsWithDelta(3250.00, (float) $lote->animais()->where('status', 'ativo')->sum('custo_aquisicao'), 0.001);
        $this->assertSame('vendido', $animais[0]->fresh()->status);
        $this->assertSame('ativo', $animais[1]->fresh()->status);
    }

    public function test_pagar_com_animal_em_arroba_vende_pelo_valor_convertido_na_cotacao(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1500, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 8, 'arroba');

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animal->id, 'cotacao_arroba' => 312.50])->assertOk();

        $venda = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();
        $this->assertEqualsWithDelta(2500.00, (float) $venda->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(2500.00, (float) $forma->fresh()->valor_liquidado_reais, 0.001);
    }

    public function test_carteira_recebe_a_saida_da_parcela_e_a_entrada_da_venda_do_animal(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk();
        app(OutboxService::class)->processarPendentes();

        $saida = Lancamento::where('forma_pagamento_id', $forma->id)->sole();
        $this->assertSame('saida', $saida->tipo);
        $this->assertEqualsWithDelta(2750.00, (float) $saida->valor, 0.001);

        $venda = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();
        $formaDaVenda = $venda->obrigacaoFinanceira->formasPagamento->sole();
        $entrada = Lancamento::where('forma_pagamento_id', $formaDaVenda->id)->sole();
        $this->assertSame('entrada', $entrada->tipo);
        $this->assertEqualsWithDelta(2750.00, (float) $entrada->valor, 0.001);
    }

    public function test_repetir_a_liquidacao_com_animal_nao_vende_de_novo(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $outro = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1000, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertOk()->assertJsonPath('ja_liquidada', false);
        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $outro->id])->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertSame(1, Venda::where('fazenda_id', $fazenda)->where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame('ativo', $outro->fresh()->status);
    }

    public function test_animal_que_nao_e_da_fazenda_recusa_e_nao_liquida_nada(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        [$outraFazenda] = $this->fazendaComDono('maria@x.com');
        $alheio = Animal::create(['fazenda_id' => $outraFazenda, 'lote_id' => null, 'custo_aquisicao' => 800, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $alheio->id])->assertStatus(422);

        $this->assertNull($forma->fresh()->pago_em);
        $this->assertSame('ativo', $alheio->fresh()->status);
        $this->assertSame(0, Venda::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
    }

    public function test_receber_animal_em_conta_a_receber_nasce_a_compra_com_o_fornecedor_generico(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_receber', 3180);
        $animaisAntes = Animal::count();

        $this->liquidar($token, $forma->id, ['meio' => 'especie'])->assertOk();

        $forma->refresh();
        $this->assertSame('especie', $forma->meio_liquidacao);
        $this->assertNotNull($forma->pago_em);
        $this->assertSame($animaisAntes + 1, Animal::count());

        $animal = Animal::findOrFail($forma->animal_id);
        $this->assertSame($fazenda, $animal->fazenda_id);
        $this->assertSame('ativo', $animal->status);
        $this->assertNull($animal->lote_id);
        $this->assertEqualsWithDelta(3180.00, (float) $animal->custo_aquisicao, 0.001);

        $compra = Compra::where('chave_idempotencia', "forma-pagamento-{$forma->id}:recebimento")->sole();
        $this->assertSame($fazenda, $compra->fazenda_id);
        $this->assertEqualsWithDelta(3180.00, (float) $compra->valor_total, 0.001);
        $this->assertSame('animal-recebido-em-pagamento', $compra->fornecedor->chave_sistema);
        $this->assertSame('Animal recebido em pagamento', $compra->fornecedor->nome);
        $this->assertNull($compra->fornecedor->fazenda_id);

        $item = CompraItem::where('compra_id', $compra->id)->sole();
        $this->assertSame($animal->id, $item->animal_id);
        $this->assertEqualsWithDelta(3180.00, (float) $item->valor, 0.001);

        $formaDaCompra = ObrigacaoFinanceira::where('compra_id', $compra->id)->sole()->formasPagamento->sole();
        $this->assertSame('a_pagar', $formaDaCompra->obrigacaoFinanceira->direcao);
        $this->assertNotNull($formaDaCompra->pago_em);
        $this->assertEqualsWithDelta(3180.00, (float) $formaDaCompra->valor_liquidado_reais, 0.001);
    }

    public function test_carteira_recebe_a_entrada_da_parcela_e_a_saida_da_compra_do_animal_recebido(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_receber', 3180);

        $this->liquidar($token, $forma->id, ['meio' => 'especie'])->assertOk();
        app(OutboxService::class)->processarPendentes();

        $entrada = Lancamento::where('forma_pagamento_id', $forma->id)->sole();
        $this->assertSame('entrada', $entrada->tipo);
        $this->assertEqualsWithDelta(3180.00, (float) $entrada->valor, 0.001);

        $compra = Compra::where('chave_idempotencia', "forma-pagamento-{$forma->id}:recebimento")->sole();
        $formaDaCompra = ObrigacaoFinanceira::where('compra_id', $compra->id)->sole()->formasPagamento->sole();
        $saida = Lancamento::where('forma_pagamento_id', $formaDaCompra->id)->sole();
        $this->assertSame('saida', $saida->tipo);
        $this->assertEqualsWithDelta(3180.00, (float) $saida->valor, 0.001);
    }

    public function test_repetir_o_recebimento_em_animal_nao_compra_de_novo(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_receber', 3180);

        $this->liquidar($token, $forma->id, ['meio' => 'especie'])->assertOk()->assertJsonPath('ja_liquidada', false);
        $animalId = $forma->fresh()->animal_id;
        $this->liquidar($token, $forma->id, ['meio' => 'especie'])->assertOk()->assertJsonPath('ja_liquidada', true);

        $this->assertSame(1, Compra::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
        $this->assertSame(1, Animal::where('fazenda_id', $fazenda)->count());
        $this->assertSame($animalId, $forma->fresh()->animal_id);
    }

    public function test_receber_animal_em_arroba_usa_o_valor_convertido(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_receber', 6, 'arroba');

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'cotacao_arroba' => 305])->assertOk();

        $animal = Animal::findOrFail($forma->fresh()->animal_id);
        $this->assertEqualsWithDelta(1830.00, (float) $animal->custo_aquisicao, 0.001);
    }

    public function test_duas_fazendas_recebendo_animal_usam_o_mesmo_generico_e_so_veem_as_proprias_compras(): void
    {
        [$fazendaA, , $tokenA] = $this->fazendaComDono('ana@x.com');
        [$fazendaB, , $tokenB] = $this->fazendaComDono('beto@x.com');
        $formaA = $this->formaPendente($fazendaA, 'a_receber', 3180);
        $formaB = $this->formaPendente($fazendaB, 'a_receber', 4270);

        $this->liquidar($tokenA, $formaA->id, ['meio' => 'especie'])->assertOk();
        $this->liquidar($tokenB, $formaB->id, ['meio' => 'especie'])->assertOk();

        $this->assertSame(1, Fornecedor::where('chave_sistema', 'animal-recebido-em-pagamento')->count());

        $comprasA = $this->como($tokenA)->getJson("/api/compras?fazenda_id={$fazendaA}")->assertOk()->json('compras');
        $comprasB = $this->como($tokenB)->getJson("/api/compras?fazenda_id={$fazendaB}")->assertOk()->json('compras');
        $this->assertCount(1, $comprasA);
        $this->assertCount(1, $comprasB);
        $this->assertEqualsWithDelta(3180.00, (float) $comprasA[0]['valor_total'], 0.001);
        $this->assertEqualsWithDelta(4270.00, (float) $comprasB[0]['valor_total'], 0.001);
        $this->assertSame($fazendaA, $comprasA[0]['fazenda_id']);
        $this->assertSame($fazendaB, $comprasB[0]['fazenda_id']);

        // a fazenda A não lê as compras da B
        $this->como($tokenA)->getJson("/api/compras?fazenda_id={$fazendaB}")->assertStatus(422);
    }

    public function test_o_fornecedor_generico_nao_aparece_na_lista_de_fornecedores(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda]);
        $this->liquidar($token, $this->formaPendente($fazenda, 'a_receber', 3180)->id, ['meio' => 'especie'])->assertOk();

        $this->assertSame(1, Fornecedor::where('chave_sistema', 'animal-recebido-em-pagamento')->count());
        $nomes = collect($this->como($token)->getJson("/api/fornecedores?fazenda_id={$fazenda}")->assertOk()->json('fornecedores'))->pluck('nome')->all();
        $this->assertContains('Marília', $nomes);
        $this->assertNotContains('Animal recebido em pagamento', $nomes);
    }

    public function test_recusa_animal_com_meio_dinheiro_e_sem_meio(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'dinheiro', 'animal_id' => $animal->id])->assertStatus(422);
        $this->liquidar($token, $forma->id, ['animal_id' => $animal->id])->assertStatus(422);

        $this->assertNull($forma->fresh()->pago_em);
        $this->assertSame('ativo', $animal->fresh()->status);
    }

    public function test_sem_meio_a_liquidacao_continua_em_dinheiro(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, [])->assertOk();

        $this->assertSame('dinheiro', $forma->fresh()->meio_liquidacao);
        $this->assertNull($forma->fresh()->animal_id);
        $this->assertEqualsWithDelta(2750.00, (float) $forma->fresh()->valor_liquidado_reais, 0.001);
    }

    public function test_recusa_meio_invalido_e_especie_a_pagar_sem_animal(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'cheque'])->assertStatus(422);
        $this->liquidar($token, $forma->id, ['meio' => 'especie'])->assertStatus(422);

        $this->assertNull($forma->fresh()->pago_em);
    }

    public function test_recusa_cotacao_em_parcela_em_reais(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_pagar', 2750);

        $this->liquidar($token, $forma->id, ['meio' => 'dinheiro', 'cotacao_arroba' => 300])->assertStatus(422);

        $this->assertNull($forma->fresh()->pago_em);
    }

    public function test_recusa_animal_id_em_conta_a_receber(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $forma = $this->formaPendente($fazenda, 'a_receber', 3180);

        $this->liquidar($token, $forma->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertStatus(422);

        $this->assertNull($forma->fresh()->pago_em);
        $this->assertSame(0, Compra::where('chave_idempotencia', 'like', 'forma-pagamento-%')->count());
    }

    public function test_arroba_exige_cotacao_nos_dois_meios(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $animal = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 1900, 'status' => 'ativo']);
        $pagar = $this->formaPendente($fazenda, 'a_pagar', 8, 'arroba');
        $receber = $this->formaPendente($fazenda, 'a_receber', 6, 'arroba');

        $this->liquidar($token, $pagar->id, ['meio' => 'dinheiro'])->assertStatus(422);
        $this->liquidar($token, $pagar->id, ['meio' => 'especie', 'animal_id' => $animal->id])->assertStatus(422);
        $this->liquidar($token, $receber->id, ['meio' => 'dinheiro'])->assertStatus(422);
        $this->liquidar($token, $receber->id, ['meio' => 'especie'])->assertStatus(422);

        $this->assertNull($pagar->fresh()->pago_em);
        $this->assertNull($receber->fresh()->pago_em);
        $this->assertSame('ativo', $animal->fresh()->status);
    }

    public function test_receber_em_dinheiro_nao_cria_animal(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('jose@x.com');
        $forma = $this->formaPendente($fazenda, 'a_receber', 3180);

        $this->liquidar($token, $forma->id, ['meio' => 'dinheiro'])->assertOk();

        $this->assertSame(0, Animal::count());
        $this->assertNull($forma->fresh()->animal_id);
    }
}
