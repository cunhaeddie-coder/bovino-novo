<?php

namespace Tests\Feature\VerticalCompraInsumo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc4, achado B6: a lista das compras de
 * insumo com o fornecedor e os itens (com a unidade), e a resposta do POST
 * com o estoque lido depois da gravação (também no reenvio).
 */
class ListaDeComprasInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    public function test_lista_com_fornecedor_itens_unidade_e_desfeita_nula_da_mais_nova_para_a_mais_antiga(): void
    {
        $planalto = $this->fornecedorNovo('Agropecuária Planalto');
        $primeira = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19],
        ], '2026-12-01', 'lista-1');
        $segunda = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 10, 'valor_unitario' => 42],
            ['insumo_novo' => ['nome' => 'Arame farpado', 'unidade' => 'm'], 'quantidade' => 1000, 'valor_unitario' => 0.62],
        ], '2026-12-03', 'lista-2', $planalto);

        $resposta = $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $resposta->assertJsonCount(2, 'compras');
        $resposta->assertJsonPath('compras.0.id', $segunda);
        $resposta->assertJsonPath('compras.1.id', $primeira);
        $this->assertStringStartsWith('2026-12-03', $resposta->json('compras.0.data_compra'));
        $resposta->assertJsonPath('compras.0.valor_total', '1040.00');
        $resposta->assertJsonPath('compras.0.fornecedor.nome', 'Agropecuária Planalto');
        $resposta->assertJsonPath('compras.0.fornecedor.id', $planalto);
        $resposta->assertJsonPath('compras.0.desfeita', null);
        $resposta->assertJsonCount(2, 'compras.0.itens');

        $itens = collect($resposta->json('compras.0.itens'))->keyBy('insumo.nome');
        $this->assertSame('frasco', $itens['Vermífugo Ivermax']['insumo']['unidade']);
        $this->assertSame($this->insumoDe('Vermífugo Ivermax')->id, $itens['Vermífugo Ivermax']['insumo']['id']);
        $this->assertEquals(10, $itens['Vermífugo Ivermax']['quantidade']);
        $this->assertEquals(42, $itens['Vermífugo Ivermax']['valor_unitario']);
        $this->assertSame('m', $itens['Arame farpado']['insumo']['unidade']);
        $this->assertEquals(1000, $itens['Arame farpado']['quantidade']);
        $this->assertEquals(0.62, $itens['Arame farpado']['valor_unitario']);

        $resposta->assertJsonPath('compras.1.fornecedor.nome', 'Casa Veterinária Cerrado');
        $resposta->assertJsonPath('compras.1.valor_total', '380.00');
        $resposta->assertJsonPath('compras.1.itens.0.insumo.unidade', 'dose');
        $resposta->assertJsonPath('compras.1.desfeita', null);
    }

    public function test_lista_de_fazenda_sem_relacao_e_recusada(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'saco'], 'quantidade' => 8, 'valor_unitario' => 21]], '2026-12-01', 'lista-3');

        $this->auth()->getJson('/api/compras-insumo?fazenda_id=999999')->assertStatus(422);
    }

    public function test_resposta_do_post_traz_o_estoque_com_o_que_entrou_e_o_saldo(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Sal mineral 25kg', 'unidade' => 'kg'], 'quantidade' => 30, 'valor_unitario' => 7.5]], '2026-11-20', 'post-estoque-0');
        $sal = $this->insumoDe('Sal mineral 25kg');

        $resposta = $this->comprar([
            ['insumo_id' => $sal->id, 'quantidade' => 20, 'valor_unitario' => 8],
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 12, 'valor_unitario' => 19],
        ], '2026-12-01', 'post-estoque-1');

        $resposta->assertStatus(201);
        $resposta->assertJsonCount(2, 'estoque');
        $estoque = collect($resposta->json('estoque'))->keyBy('nome');
        $this->assertSame($sal->id, $estoque['Sal mineral 25kg']['insumo_id']);
        $this->assertSame('kg', $estoque['Sal mineral 25kg']['unidade']);
        $this->assertEquals(20, $estoque['Sal mineral 25kg']['entrou']);
        $this->assertEquals(50, $estoque['Sal mineral 25kg']['saldo']);
        $this->assertSame('dose', $estoque['Vacina contra aftosa']['unidade']);
        $this->assertEquals(12, $estoque['Vacina contra aftosa']['entrou']);
        $this->assertEquals(12, $estoque['Vacina contra aftosa']['saldo']);
    }

    public function test_reenvio_traz_o_estoque_de_agora_e_nao_grava_de_novo(): void
    {
        $itens = [['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19]];
        $this->comprarOk($itens, '2026-12-01', 'post-reenvio-1');
        $vacina = $this->insumoDe('Vacina contra aftosa');
        $this->usarNaSaude($vacina->id, 3, 'post-reenvio-uso', 3)->assertStatus(201);
        $antes = $this->contagens();

        $resposta = $this->comprar($itens, '2026-12-01', 'post-reenvio-1');

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('reenvio_detectado', true);
        $resposta->assertJsonCount(1, 'estoque');
        $resposta->assertJsonPath('estoque.0.insumo_id', $vacina->id);
        $resposta->assertJsonPath('estoque.0.unidade', 'dose');
        $this->assertEquals(20, $resposta->json('estoque.0.entrou'));
        $this->assertEquals(17, $resposta->json('estoque.0.saldo'));
        $this->assertSame($antes, $this->contagens());
    }
}
