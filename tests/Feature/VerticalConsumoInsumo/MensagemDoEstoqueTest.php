<?php

namespace Tests\Feature\VerticalConsumoInsumo;

use App\Models\Insumo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalCompraInsumo\PreparaFazendaDeInsumo;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc3, achado B9: a mensagem de estoque curto
 * na Saúde diz a quantidade com a unidade ("Só há 2 doses de ... no
 * estoque."); sem unidade, sem a palavra. Sem efeito, como sempre.
 */
class MensagemDoEstoqueTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    private function recusa(Insumo $insumo, float $pedido, string $chave, string $mensagem): void
    {
        $antes = $this->contagens();

        $resposta = $this->usarNaSaude($insumo->id, $pedido, $chave);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', $mensagem);
        $this->assertSame($antes['insumos'], $this->contagens()['insumos']);
        $this->assertSame($antes['consumos_insumo'], $this->contagens()['consumos_insumo']);
        $this->assertSame($antes['eventos_saude'], $this->contagens()['eventos_saude']);
    }

    public function test_dose_no_plural(): void
    {
        $vacina = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 2, 'unidade' => 'dose']);

        $this->recusa($vacina, 5, 'msg-dose', 'Só há 2 doses de Vacina contra aftosa no estoque.');
        $this->assertEquals(2, $vacina->fresh()->quantidade);
    }

    public function test_dose_no_singular(): void
    {
        $vacina = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra brucelose', 'quantidade' => 1, 'unidade' => 'dose']);

        $this->recusa($vacina, 4, 'msg-singular', 'Só há 1 dose de Vacina contra brucelose no estoque.');
    }

    public function test_quantidade_com_casas_usa_virgula(): void
    {
        $leite = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Iodo do umbigo', 'quantidade' => 2.5, 'unidade' => 'litro']);

        $this->recusa($leite, 3, 'msg-litro', 'Só há 2,5 litros de Iodo do umbigo no estoque.');
    }

    public function test_insumo_sem_unidade_fica_sem_a_palavra(): void
    {
        $sal = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sal antigo', 'quantidade' => 2]);

        $this->recusa($sal, 9, 'msg-sem-unidade', 'Só há 2 de Sal antigo no estoque.');
    }

    public function test_arame_comprado_em_metros_aparece_no_estoque_e_na_mensagem(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Arame farpado', 'unidade' => 'm'], 'quantidade' => 1000, 'valor_unitario' => 0.62],
        ], '2026-12-02', 'msg-arame-compra');
        $arame = $this->insumoDe('Arame farpado');

        $estoque = $this->auth()->getJson("/api/insumos/{$arame->id}?fazenda_id={$this->fazenda}");
        $estoque->assertStatus(200);
        $estoque->assertJsonPath('insumo.unidade', 'm');
        $estoque->assertJsonPath('insumo.quantidade', '1000.00');
        $estoque->assertJsonPath('insumo.valor_referencia', '0.62');
        $estoque->assertJsonPath('movimentos.0.quantidade', '1000.00');

        $this->recusa($arame, 1500, 'msg-arame', 'Só há 1.000 m de Arame farpado no estoque.');
    }
}
