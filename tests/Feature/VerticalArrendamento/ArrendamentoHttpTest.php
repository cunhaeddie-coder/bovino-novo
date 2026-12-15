<?php

namespace Tests\Feature\VerticalArrendamento;

use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Primeira exposição HTTP real do Vertical Arrendamento (wireframe
 * aprovado 16/09/2026). Nenhuma regra de domínio nova: ArrendamentoController
 * é thin wrapper sobre ArrendamentoService, já provado desde o Vertical 12.
 */
class ArrendamentoHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->fornecedor = Fornecedor::create(['nome' => 'Fazenda Vizinha', 'fazenda_dona_id' => $this->fazenda])->id;
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function pedido(string $chave, array $troca = []): array
    {
        return array_replace([
            'fazenda_id' => $this->fazenda,
            'fornecedor_id' => $this->fornecedor,
            'valor_parcela' => 1000.50,
            'periodicidade' => 'mensal',
            'data_inicio' => '2026-10-01',
            'data_fim' => '2027-09-30',
            'chave_idempotencia' => $chave,
        ], $troca);
    }

    public function test_registrar_arrendamento_via_http_retorna_201_com_as_parcelas_e_200_no_reenvio(): void
    {
        $resposta = $this->auth()->postJson('/api/arrendamentos', $this->pedido('arrendamento-http-1', ['data_inicio' => '2026-10-01 00:00:00']));

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('arrendamento.numero_parcelas', 12);
        $resposta->assertJsonPath('arrendamento.valor_total', '12006.00');
        $this->assertCount(12, $resposta->json('arrendamento.parcelas'));

        $formasPagamento = $this->auth()->getJson("/api/formas-pagamento?fazenda_id={$this->fazenda}&status=pendente");
        $formasPagamento->assertStatus(200);
        $this->assertCount(12, $formasPagamento->json('formas_pagamento'));
        $origem = $formasPagamento->json('formas_pagamento.0.origem');
        $this->assertSame('arrendamento', $origem['tipo']);
        $this->assertSame($resposta->json('arrendamento.id'), $origem['id']);
        $this->assertSame('Fazenda Vizinha', $origem['outra_parte']);
        $this->assertFalse($origem['desfeita']);

        $this->auth()->postJson('/api/arrendamentos', $this->pedido('arrendamento-http-1', ['data_inicio' => '2026-10-01 00:00:00']))
            ->assertStatus(200)->assertJsonPath('reenvio_detectado', true);
    }

    public function test_a_rota_de_gerar_parcela_nao_existe_mais(): void
    {
        $id = $this->auth()->postJson('/api/arrendamentos', $this->pedido('arrendamento-http-2'))->json('arrendamento.id');

        $this->auth()->postJson("/api/arrendamentos/{$id}/gerar-parcela")->assertStatus(404);
    }

    public function test_datas_fora_do_formato_e_o_pedido_antigo_com_valor_total_sao_recusados(): void
    {
        $this->auth()->postJson('/api/arrendamentos', $this->pedido('http-d1', ['data_inicio' => '01/10/2026']))->assertStatus(422);
        $this->auth()->postJson('/api/arrendamentos', $this->pedido('http-d2', ['data_fim' => 'amanhã']))->assertStatus(422);
        $this->auth()->postJson('/api/arrendamentos', $this->pedido('http-d3', ['primeiro_vencimento' => '2026-10-1x']))->assertStatus(422);

        $antigo = $this->pedido('http-d4');
        unset($antigo['valor_parcela']);
        $this->auth()->postJson('/api/arrendamentos', $antigo + ['valor_total' => 12000])->assertStatus(422);
    }

    public function test_a_frase_da_fa1_chega_na_resposta(): void
    {
        $this->auth()->postJson('/api/arrendamentos', $this->pedido('http-f1', ['data_fim' => '2027-09-15']))
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 31/08/2027 (11 meses) ou em 30/09/2027 (12 meses).');
        $this->auth()->postJson('/api/arrendamentos', $this->pedido('http-f2', ['valor_parcela' => 0]))
            ->assertStatus(422)
            ->assertJsonPath('mensagem', 'O valor de cada parcela tem de ser maior que zero.');
    }

    public function test_listar_arrendamentos_via_http_isola_por_fazenda(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra Fazenda'])->id;

        $this->auth()->getJson("/api/arrendamentos?fazenda_id={$outraFazenda}")->assertStatus(422);
    }

    public function test_a_lista_e_o_contrato_aberto_leem_o_que_o_registro_gravou(): void
    {
        $id = $this->auth()->postJson('/api/arrendamentos', $this->pedido('arrendamento-http-3', ['valor_parcela' => 777.77, 'data_fim' => '2027-03-31']))->json('arrendamento.id');

        $lista = $this->auth()->getJson("/api/arrendamentos?fazenda_id={$this->fazenda}")->assertOk();
        $lista->assertJsonPath('arrendamentos.0.id', $id);
        $lista->assertJsonPath('arrendamentos.0.numero_parcelas', 6);
        $lista->assertJsonPath('arrendamentos.0.valor_total', '4666.62');
        $lista->assertJsonPath('arrendamentos.0.fornecedor.nome', 'Fazenda Vizinha');

        $aberto = $this->auth()->getJson("/api/arrendamentos/{$id}?fazenda_id={$this->fazenda}")->assertOk();
        $aberto->assertJsonPath('registrado_por', 'José');
        $this->assertCount(6, $aberto->json('arrendamento.parcelas'));
    }

    public function test_registrar_arrendamento_sem_token_retorna_401(): void
    {
        $this->postJson('/api/arrendamentos', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }
}
