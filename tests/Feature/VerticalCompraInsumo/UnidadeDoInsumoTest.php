<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Insumo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_informar_outra_unidade_e_recusado_e_manda_para_o_editar(): void
    {
        $antigo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 17]);
        $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'dose'])->assertStatus(200);

        $resposta = $this->auth()->postJson("/api/insumos/{$antigo->id}/unidade", ['fazenda_id' => $this->fazenda, 'unidade' => 'frasco']);

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'A unidade do insumo Vacina contra aftosa já é dose. Para corrigir, use o Editar.');
        $this->assertSame('dose', $antigo->fresh()->unidade);
        $this->assertSame(1, EventoDominio::where('tipo', 'insumo_unidade_informada')->count());
    }

    // ---- o Editar corrige a unidade (LP21, QP5 = B) ----------------------------------------------

    public function test_o_editar_troca_so_o_nome_da_unidade_e_o_numero_do_estoque_fica(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Ivermectina', 'unidade' => 'dose'], 'quantidade' => 500, 'valor_unitario' => 1.35]], '2026-12-02', 'edit-unid-1');
        $ivermectina = $this->insumoDe('Ivermectina')->id;
        $this->usarNaSaude($ivermectina, 37.5, 'edit-unid-saude', 2)->assertStatus(201);

        $r = $this->auth()->patchJson("/api/insumos/{$ivermectina}", ['fazenda_id' => $this->fazenda, 'unidade' => 'ml', 'chave_idempotencia' => 'edit-unid-2']);

        $r->assertStatus(200);
        $r->assertJsonPath('insumo.unidade', 'ml');
        $insumo = $this->insumoDe('Ivermectina');
        $this->assertSame('ml', $insumo->unidade);
        $this->assertEquals(462.5, $insumo->quantidade, 'o número não muda');
        $this->assertEquals(1.35, $insumo->valor_referencia);
        $evento = EventoDominio::where('tipo', 'insumo_cadastro_corrigido')->sole();
        $this->assertSame('dose', $evento->payload['antes']['unidade']);
        $this->assertSame('ml', $evento->payload['depois']['unidade']);
        $this->assertSame(0, DB::table('conversoes_insumo')->count(), 'corrigir a unidade não é converter');

        $leitura = $this->auth()->getJson("/api/insumos/{$ivermectina}?fazenda_id={$this->fazenda}")->assertOk();
        $leitura->assertJsonPath('insumo.unidade', 'ml');
        $this->assertSame(['ml', 'ml'], collect($leitura->json('movimentos'))->pluck('unidade')->all(), 'as compras e os usos de antes passam a mostrar mL');
        $this->assertEquals(462.5, $leitura->json('soma_dos_movimentos'));
    }

    public function test_o_editar_nao_aceita_unidade_fora_da_lista_e_a_mesma_unidade_nao_faz_nada(): void
    {
        $insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Ivermectina', 'quantidade' => 500, 'unidade' => 'dose']);

        $this->auth()->patchJson("/api/insumos/{$insumo->id}", ['fazenda_id' => $this->fazenda, 'unidade' => 'galão', 'chave_idempotencia' => 'edit-unid-3'])->assertStatus(422);
        $this->auth()->patchJson("/api/insumos/{$insumo->id}", ['fazenda_id' => $this->fazenda, 'unidade' => 'dose', 'chave_idempotencia' => 'edit-unid-4'])->assertStatus(200);

        $this->assertSame('dose', $insumo->fresh()->unidade);
        $this->assertSame(0, EventoDominio::where('tipo', 'insumo_cadastro_corrigido')->count());
    }

    // ---- a unidade conferida na compra de insumo (LP24) -------------------------------------------

    public function test_o_item_de_um_insumo_que_ja_existe_confere_a_unidade_que_a_tela_mostrou(): void
    {
        $insumo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 17, 'unidade' => 'dose']);
        $antes = $this->contagens();

        $this->comprar([['insumo_id' => $insumo->id, 'quantidade' => 4, 'valor_unitario' => 3.9, 'unidade' => 'frasco']], '2026-12-03', 'confere-1')
            ->assertStatus(422)->assertJsonPath('mensagem', 'A unidade de Vacina contra aftosa mudou para dose. Confira a quantidade.');
        $this->assertSame($antes, $this->contagens());
        $this->assertEquals(17, $insumo->fresh()->quantidade);

        $this->comprarOk([['insumo_id' => $insumo->id, 'quantidade' => 4, 'valor_unitario' => 3.9, 'unidade' => 'dose']], '2026-12-03', 'confere-2');
        $this->comprarOk([['insumo_id' => $insumo->id, 'quantidade' => 6, 'valor_unitario' => 4.1]], '2026-12-04', 'confere-3');

        $this->assertEquals(27, $insumo->fresh()->quantidade, 'sem a unidade também vale: o site velho não a manda');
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
