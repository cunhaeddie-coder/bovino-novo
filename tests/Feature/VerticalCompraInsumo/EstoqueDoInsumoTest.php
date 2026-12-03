<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoSaude;
use App\Models\Fazenda;
use App\Models\Insumo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc3, achado B6: o estoque de um insumo com as
 * entradas e as saídas, e a soma dos movimentos sempre igual ao saldo.
 */
class EstoqueDoInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    public function test_estoque_da_vacina_com_compra_e_uso_e_a_soma_igual_ao_saldo(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19],
        ], '2026-12-01', 'estoque-vacina-compra');
        $vacina = $this->insumoDe('Vacina contra aftosa');
        $uso = $this->usarNaSaude($vacina->id, 3, 'estoque-vacina-uso', 3);
        $uso->assertStatus(201);

        $resposta = $this->auth()->getJson("/api/insumos/{$vacina->id}?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('insumo.id', $vacina->id);
        $resposta->assertJsonPath('insumo.nome', 'Vacina contra aftosa');
        $resposta->assertJsonPath('insumo.unidade', 'dose');
        $resposta->assertJsonPath('insumo.quantidade', '17.00');
        $resposta->assertJsonPath('insumo.valor_referencia', '19.00');
        $resposta->assertJsonCount(2, 'movimentos');
        $resposta->assertJsonPath('movimentos.0.tipo', 'uso');
        $resposta->assertJsonPath('movimentos.0.data', '2026-12-03');
        $resposta->assertJsonPath('movimentos.0.quantidade', '-3.00');
        $resposta->assertJsonPath('movimentos.0.descricao', 'Vacinação contra aftosa');
        $resposta->assertJsonPath('movimentos.0.animais', 3);
        $resposta->assertJsonPath('movimentos.0.evento_saude_id', EventoSaude::sole()->id);
        $resposta->assertJsonPath('movimentos.1.tipo', 'compra');
        $resposta->assertJsonPath('movimentos.1.data', '2026-12-01');
        $resposta->assertJsonPath('movimentos.1.quantidade', '20.00');
        $resposta->assertJsonPath('movimentos.1.fornecedor', 'Casa Veterinária Cerrado');
        $resposta->assertJsonPath('movimentos.1.desfeita', false);
        $this->assertNotNull($resposta->json('movimentos.1.compra_insumo_id'));
        $resposta->assertJsonPath('soma_dos_movimentos', '17.00');
    }

    public function test_dois_insumos_com_valores_diferentes_somam_cada_um_o_proprio_saldo(): void
    {
        $outroFornecedor = $this->fornecedorNovo('Agropecuária Planalto');
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'dose'], 'quantidade' => 20, 'valor_unitario' => 19],
        ], '2026-12-01', 'estoque-dois-1');
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Sal mineral 25kg', 'unidade' => 'kg'], 'quantidade' => 40, 'valor_unitario' => 7.5],
        ], '2026-11-20', 'estoque-dois-2', $outroFornecedor);
        $sal = $this->insumoDe('Sal mineral 25kg');
        $this->comprarOk([['insumo_id' => $sal->id, 'quantidade' => 10, 'valor_unitario' => 8.25]], '2026-12-02', 'estoque-dois-3', $outroFornecedor);
        $this->usarNaSaude($sal->id, 5, 'estoque-dois-uso', 1, '2026-12-03 08:00:00', 'Suplemento do lote 4')->assertStatus(201);

        $resposta = $this->auth()->getJson("/api/insumos/{$sal->id}?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('insumo.quantidade', '45.00');
        $resposta->assertJsonPath('insumo.valor_referencia', '8.25');
        $resposta->assertJsonCount(3, 'movimentos');
        $resposta->assertJsonPath('movimentos.0.tipo', 'uso');
        $resposta->assertJsonPath('movimentos.0.quantidade', '-5.00');
        $resposta->assertJsonPath('movimentos.1.data', '2026-12-02');
        $resposta->assertJsonPath('movimentos.1.quantidade', '10.00');
        $resposta->assertJsonPath('movimentos.1.fornecedor', 'Agropecuária Planalto');
        $resposta->assertJsonPath('movimentos.2.data', '2026-11-20');
        $resposta->assertJsonPath('movimentos.2.quantidade', '40.00');
        $resposta->assertJsonPath('soma_dos_movimentos', '45.00');

        $soma = array_sum(array_map(fn ($m) => (float) $m['quantidade'], $resposta->json('movimentos')));
        $this->assertEqualsWithDelta((float) $resposta->json('insumo.quantidade'), $soma, 0.001);

        $vacina = $this->insumoDe('Vacina contra aftosa');
        $outra = $this->auth()->getJson("/api/insumos/{$vacina->id}?fazenda_id={$this->fazenda}");
        $outra->assertJsonPath('insumo.quantidade', '20.00');
        $outra->assertJsonPath('soma_dos_movimentos', '20.00');
        $outra->assertJsonCount(1, 'movimentos');
    }

    public function test_insumo_de_outra_fazenda_e_inexistente_dao_a_mesma_resposta(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheio = Insumo::create(['fazenda_id' => $outra, 'nome' => 'Vacina contra aftosa', 'quantidade' => 9]);

        $deOutra = $this->auth()->getJson("/api/insumos/{$alheio->id}?fazenda_id={$this->fazenda}");
        $inexistente = $this->auth()->getJson("/api/insumos/987654?fazenda_id={$this->fazenda}");

        $deOutra->assertStatus(422);
        $deOutra->assertJsonPath('mensagem', 'Insumo não encontrado.');
        $inexistente->assertStatus(422);
        $inexistente->assertJsonPath('mensagem', 'Insumo não encontrado.');
    }

    public function test_sem_token_retorna_401(): void
    {
        $this->getJson("/api/insumos/1?fazenda_id={$this->fazenda}")->assertStatus(401);
    }
}
