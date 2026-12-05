<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Insumo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Acertos da etapa 2 (item 5), DAc3, achado B6: o insumo novo exige a unidade
 * (lista do sistema), o que já existe usa a dele e o insumo antigo ganha a
 * unidade uma vez só (corrigir fica para a etapa 4).
 */
class UnidadeDoInsumoTest extends TestCase
{
    use PreparaFazendaDeInsumo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazendaDeInsumo();
    }

    public function test_insumo_novo_sem_unidade_e_recusado_sem_efeito(): void
    {
        $antes = $this->contagens();

        $resposta = $this->comprar([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax'], 'quantidade' => 12, 'valor_unitario' => 37],
        ], '2026-12-01', 'unidade-sem-1');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Escolha a unidade do insumo novo.');
        $this->assertSame($antes, $this->contagens());
    }

    public function test_insumo_novo_com_unidade_grava_a_unidade(): void
    {
        $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Vermífugo Ivermax', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 37],
            ['insumo_novo' => ['nome' => 'Arame farpado', 'unidade' => 'm'], 'quantidade' => 1000, 'valor_unitario' => 0.62],
        ], '2026-12-01', 'unidade-ok-1');

        $this->assertSame('frasco', $this->insumoDe('Vermífugo Ivermax')->unidade);
        $this->assertSame('m', $this->insumoDe('Arame farpado')->unidade);
    }

    public function test_cada_unidade_da_lista_e_aceita(): void
    {
        $itens = [];
        foreach (['dose', 'ml', 'litro', 'kg', 'saco', 'frasco', 'unidade', 'm'] as $i => $unidade) {
            $itens[] = ['insumo_novo' => ['nome' => "Item {$unidade}", 'unidade' => $unidade], 'quantidade' => 3 + $i, 'valor_unitario' => 5 + $i];
        }

        $this->comprarOk($itens, '2026-12-01', 'unidade-lista-1');

        foreach (['dose', 'ml', 'litro', 'kg', 'saco', 'frasco', 'unidade', 'm'] as $unidade) {
            $this->assertSame($unidade, $this->insumoDe("Item {$unidade}")->unidade);
        }
    }

    public function test_unidade_fora_da_lista_e_recusada_sem_efeito(): void
    {
        $antes = $this->contagens();

        $resposta = $this->comprar([
            ['insumo_novo' => ['nome' => 'Sal proteinado', 'unidade' => 'tonelada'], 'quantidade' => 4, 'valor_unitario' => 910],
        ], '2026-12-01', 'unidade-fora-1');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Unidade inválida: use dose, mL, litro, kg, saco, frasco, unidade ou m.');
        $this->assertSame($antes, $this->contagens());
    }

    public function test_insumo_que_ja_existe_usa_a_unidade_dele(): void
    {
        $insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Ração de engorda', 'quantidade' => 30, 'unidade' => 'saco']);

        $this->comprarOk([['insumo_id' => $insumo->id, 'quantidade' => 25, 'valor_unitario' => 88]], '2026-12-02', 'unidade-existente-1');

        $this->assertSame('saco', $insumo->fresh()->unidade);
        $this->assertEquals(55, $insumo->fresh()->quantidade);
    }

    public function test_informar_a_unidade_de_um_insumo_antigo_grava_e_gera_o_evento(): void
    {
        $antigo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 17]);

        $resposta = $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'dose']);

        $resposta->assertStatus(200);
        $this->assertSame('dose', $antigo->fresh()->unidade);
        $evento = EventoDominio::where('tipo', 'insumo_unidade_informada')->sole();
        $this->assertSame("insumo:{$antigo->id}:unidade:evento", $evento->chave_idempotencia);
        $this->assertSame($this->fazenda, $evento->fazenda_id);
        $this->assertSame('dose', $evento->payload['unidade']);
    }

    public function test_informar_a_mesma_unidade_de_novo_nao_tem_efeito(): void
    {
        $antigo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sal mineral', 'quantidade' => 40]);
        $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'kg'])->assertStatus(200);

        $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'kg'])->assertStatus(200);

        $this->assertSame('kg', $antigo->fresh()->unidade);
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_unidade_informada')->count());
    }

    public function test_informar_outra_unidade_e_recusado_e_manda_para_a_etapa_4(): void
    {
        $antigo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 17]);
        $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'dose'])->assertStatus(200);

        $resposta = $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'frasco']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'A unidade do insumo Vacina contra aftosa já é dose; corrigir fica para a etapa 4.');
        $this->assertSame('dose', $antigo->fresh()->unidade);
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_unidade_informada')->count());
    }

    public function test_unidade_fora_da_lista_na_informacao_e_recusada(): void
    {
        $antigo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Mata-bicheira', 'quantidade' => 6]);

        $resposta = $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'galão']);

        $resposta->assertStatus(422);
        $this->assertNull($antigo->fresh()->unidade);
        $this->assertSame(0, EventoDominio::where('tipo', 'insumo_unidade_informada')->count());
    }

    public function test_informar_a_unidade_de_insumo_de_outra_fazenda_diz_nao_encontrado(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheio = Insumo::create(['fazenda_id' => $outra, 'nome' => 'Vacina contra aftosa', 'quantidade' => 9]);

        $resposta = $this->auth()->postJson("/api/insumos/{$alheio->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'dose']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Insumo não encontrado.');
        $this->assertNull($alheio->fresh()->unidade);
        $this->assertSame(0, EventoDominio::where('tipo', 'insumo_unidade_informada')->count());
    }

    public function test_lista_de_insumos_traz_a_unidade(): void
    {
        Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Cal', 'quantidade' => 2, 'unidade' => 'saco']);
        Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sem unidade', 'quantidade' => 2]);

        $resposta = $this->auth()->getJson("/api/insumos?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('insumos.0.nome', 'Cal');
        $resposta->assertJsonPath('insumos.0.unidade', 'saco');
        $resposta->assertJsonPath('insumos.1.unidade', null);
    }
}
