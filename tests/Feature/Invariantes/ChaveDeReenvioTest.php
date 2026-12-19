<?php

namespace Tests\Feature\Invariantes;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Gta;
use App\Models\Kyc;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\FormaPagamentoService;
use App\Services\GtaService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AU2 e AU3 da auditoria das invariantes (12/2026): a chave de reenvio que vem
 * do cliente não invade o espaço das chaves que os serviços derivam, e o reenvio
 * que devolve um registro já existente só vale se ele for o da operação.
 */
class ChaveDeReenvioTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $usuario;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista']);
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        $fazenda->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $usuario = app(AuthService::class)->registrar('Dono', 'dono@boavista.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);
        $this->fazenda = $fazenda->id;
        $this->usuario = $usuario->id;
        $this->token = Usuario::findOrFail($usuario->id)->createToken('teste')->plainTextToken;
    }

    private function animal(float $custo): Animal
    {
        return Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    /** $reservaExceto: a venda "achada" pela chave da GTA nasce com os animais dela reservados (pacote 5): passa com o `exceto` da própria GTA. */
    private function vendaDireta(array $animais, float $valor, string $chave, array $reservaExceto = []): Venda
    {
        return app(VendaService::class)->registrarSemAcesso(
            $this->usuario, $this->fazenda, array_map(fn ($a) => $a->id, $animais), $valor, '2026-12-01 10:00:00', $chave,
            null, null, true, $reservaExceto
        )['venda'];
    }

    private function gta(array $animais, float $valor, string $chave): Gta
    {
        return app(GtaService::class)->registrar(
            $this->usuario, $this->fazenda, array_map(fn ($a) => $a->id, $animais), 'Frigorífico Aurora',
            count($animais), $valor, '2026-12-02 09:00:00', $chave
        )['gta'];
    }

    private function parcelaAPagar(float $valor): FormaPagamento
    {
        $origem = Compra::create([
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Marília '.uniqid()])->id,
            'chave_idempotencia' => 'compra-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => $valor,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'compra_id' => $origem->id, 'direcao' => 'a_pagar', 'valor' => $valor]);

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela', 'unidade' => 'dinheiro',
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
    }

    // ---- a regra única da chave que vem do cliente ----

    public function test_a_chave_de_reenvio_do_cliente_nao_pode_ter_dois_pontos(): void
    {
        $animal = $this->animal(2100);

        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/gtas', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal->id], 'destino' => 'Frigorífico Aurora',
            'valor_bruto' => 7300, 'data_emissao' => '2026-12-02 09:00:00', 'chave_idempotencia' => 'abc-17:venda',
        ])->assertStatus(422)->assertJsonStructure(['mensagem']);

        $this->assertSame(0, Gta::count());
    }

    public function test_a_chave_de_reenvio_do_cliente_nao_pode_usar_os_prefixos_reservados(): void
    {
        $animal = $this->animal(2100);

        foreach (['forma-pagamento-41', 'Forma-Pagamento-41', 'sugestao-9'] as $chave) {
            $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/vendas', [
                'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal->id], 'valor_bruto' => 6400,
                'data_venda' => '2026-12-02 09:00:00', 'chave_idempotencia' => $chave,
            ])->assertStatus(422);
        }

        $this->assertSame(0, Venda::count());
        $this->assertSame('ativo', $animal->fresh()->status);
    }

    public function test_uma_chave_comum_continua_sendo_aceita(): void
    {
        $animal = $this->animal(2100);

        $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/vendas', [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$animal->id], 'valor_bruto' => 6400,
            'data_venda' => '2026-12-02 09:00:00', 'chave_idempotencia' => '3f0c9a52-7d1e-4b8a-9c36-2e5d8f1a7b40',
        ])->assertSuccessful();
    }

    // ---- GTA: a venda achada pela chave tem de ser a da GTA ----

    public function test_a_chave_de_reenvio_de_uma_gta_nao_devolve_a_venda_de_outra_operacao(): void
    {
        $dela = $this->animal(2100);
        $outro = $this->animal(1800);
        $gta = $this->gta([$dela], 7300, 'gta-embarque-31');
        $alheia = $this->vendaDireta([$outro], 4150, 'gta-embarque-31:venda');

        try {
            app(GtaService::class)->concluir($this->usuario, $gta->id);
            $this->fail('A GTA não podia ligar a venda de outra operação.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('outra venda', $e->getMessage());
        }

        $this->assertSame('emitida', $gta->fresh()->status);
        $this->assertNull($gta->fresh()->venda_id);
        $this->assertSame('ativo', $dela->fresh()->status);
        $this->assertSame(1, Venda::count());
        $this->assertSame($alheia->id, Venda::sole()->id);
    }

    public function test_a_gta_recusa_a_venda_achada_com_os_mesmos_animais_e_valor_diferente(): void
    {
        $animal = $this->animal(2100);
        $gta = $this->gta([$animal], 7300, 'gta-embarque-32');
        $this->vendaDireta([$animal], 5200, 'gta-embarque-32:venda', ['gta' => $gta->id]);

        $this->expectException(DomainException::class);
        app(GtaService::class)->concluir($this->usuario, $gta->id);
    }

    public function test_o_reenvio_legitimo_da_gta_devolve_a_mesma_venda(): void
    {
        $animal = $this->animal(2100);
        $gta = $this->gta([$animal], 7300, 'gta-embarque-33');
        $propria = $this->vendaDireta([$animal], 7300, 'gta-embarque-33:venda', ['gta' => $gta->id]);

        $resultado = app(GtaService::class)->concluir($this->usuario, $gta->id);

        $this->assertSame($propria->id, $resultado['venda']->id);
        $this->assertSame('concluida', $gta->fresh()->status);
        $this->assertSame($propria->id, $gta->fresh()->venda_id);
        $this->assertSame(1, Venda::count());

        $segundo = app(GtaService::class)->concluir($this->usuario, $gta->id);
        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame(1, Venda::count());
    }

    // ---- pagamento com animal: a venda achada pela chave tem de ser a da parcela ----

    public function test_a_chave_do_pagamento_com_animal_nao_devolve_a_venda_de_outra_operacao(): void
    {
        $meu = $this->animal(1900);
        $outro = $this->animal(2300);
        $forma = $this->parcelaAPagar(2750);
        $alheia = $this->vendaDireta([$outro], 3600, "forma-pagamento-{$forma->id}:especie");

        try {
            app(FormaPagamentoService::class)->liquidar($this->usuario, $forma->id, $meu->id, null, 'especie');
            $this->fail('O pagamento não podia devolver a venda de outra operação.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('outra venda', $e->getMessage());
        }

        $this->assertNull($forma->fresh()->pago_em);
        $this->assertSame('ativo', $meu->fresh()->status);
        $this->assertSame(1, Venda::count());
        $this->assertSame($alheia->id, Venda::sole()->id);
    }

    public function test_o_pagamento_com_animal_da_mesma_operacao_reaproveita_a_venda_igual(): void
    {
        $meu = $this->animal(1900);
        $forma = $this->parcelaAPagar(2750);
        $propria = $this->vendaDireta([$meu], 2750, "forma-pagamento-{$forma->id}:especie");

        app(FormaPagamentoService::class)->liquidar($this->usuario, $forma->id, $meu->id, null, 'especie');

        $this->assertNotNull($forma->fresh()->pago_em);
        $this->assertSame(1, Venda::count());
        $this->assertSame($propria->id, Venda::sole()->id);
    }
}
