<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    // PDT-A2 (DPT5): a unidade da compra e o que o desfazer tira hoje.

    private function converterEmDoses(int $insumo, string $chave, int $porFrasco = 50)
    {
        return $this->auth()->postJson("/api/insumos/{$insumo}/conversao", [
            'fazenda_id' => $this->fazenda, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => $porFrasco,
            'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => $chave,
        ]);
    }

    private function itemDaLista(int $compra, string $nome): array
    {
        $r = $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}")->assertOk();

        return collect($r->json('compras'))->firstWhere('id', $compra)['itens'][0] + ['_todos' => collect(collect($r->json('compras'))->firstWhere('id', $compra)['itens'])->keyBy('insumo.nome')->get($nome)];
    }

    public function test_compra_em_frascos_e_insumo_que_passou_a_contar_por_dose_traz_a_unidade_da_compra_e_a_quantidade_de_hoje(): void
    {
        $compra = $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 12, 'valor_unitario' => 91.5]], '2026-12-01', 'pdt-a2-1');
        $vacina = $this->insumoDe('Vacina contra aftosa');

        $antes = $this->itemDaLista($compra, 'Vacina contra aftosa');
        $this->assertSame('frasco', $antes['unidade']);
        $this->assertSame('12.00', $antes['quantidade']);
        $this->assertSame('12.00', $antes['quantidade_hoje']);

        $conversao = (int) $this->converterEmDoses($vacina->id, 'pdt-a2-conv')->assertStatus(201)->json('conversao.id');

        $item = $this->itemDaLista($compra, 'Vacina contra aftosa');
        $this->assertSame('frasco', $item['unidade']);
        $this->assertSame('12.00', $item['quantidade']);
        $this->assertSame('600.00', $item['quantidade_hoje']);
        $this->assertSame('dose', $item['insumo']['unidade']);

        $this->auth()->postJson("/api/insumos/conversoes/{$conversao}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'pdt-a2-desfaz'])->assertStatus(201);

        $volta = $this->itemDaLista($compra, 'Vacina contra aftosa');
        $this->assertSame('frasco', $volta['unidade']);
        $this->assertSame('12.00', $volta['quantidade_hoje']);
        $this->assertSame('frasco', $volta['insumo']['unidade']);
    }

    public function test_insumo_sem_mudanca_tem_a_unidade_de_hoje_e_a_quantidade_hoje_igual_a_quantidade(): void
    {
        $compra = $this->comprarOk([
            ['insumo_novo' => ['nome' => 'Sal mineral 25kg', 'unidade' => 'kg'], 'quantidade' => 37.5, 'valor_unitario' => 7.25],
            ['insumo_novo' => ['nome' => 'Arame farpado', 'unidade' => 'm'], 'quantidade' => 1000, 'valor_unitario' => 0.62],
        ], '2026-12-02', 'pdt-a2-2');

        $sal = $this->itemDaLista($compra, 'Sal mineral 25kg')['_todos'];
        $this->assertSame('kg', $sal['unidade']);
        $this->assertSame('37.50', $sal['quantidade']);
        $this->assertSame('37.50', $sal['quantidade_hoje']);
        $arame = $this->itemDaLista($compra, 'Arame farpado')['_todos'];
        $this->assertSame('m', $arame['unidade']);
        $this->assertSame('1000.00', $arame['quantidade_hoje']);
    }

    public function test_a_quantidade_hoje_e_o_que_o_desfazer_da_compra_tira_de_fato(): void
    {
        $primeira = $this->comprarOk([['insumo_novo' => ['nome' => 'Vacina contra aftosa', 'unidade' => 'frasco'], 'quantidade' => 6, 'valor_unitario' => 100]], '2026-12-01', 'pdt-a2-3a');
        $vacina = $this->insumoDe('Vacina contra aftosa');
        $segunda = $this->comprarOk([['insumo_id' => $vacina->id, 'quantidade' => 4, 'valor_unitario' => 91.5]], '2026-12-02', 'pdt-a2-3b');
        $this->converterEmDoses($vacina->id, 'pdt-a2-3-conv', 30)->assertStatus(201);
        $terceira = $this->comprarOk([['insumo_id' => $vacina->id, 'quantidade' => 25, 'valor_unitario' => 3.1]], '2026-12-03', 'pdt-a2-3c');
        $this->assertEquals(325, $this->insumoDe('Vacina contra aftosa')->quantidade);

        $r = $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}")->assertOk();
        $itens = collect($r->json('compras'))->keyBy('id')->map(fn ($c) => $c['itens'][0]);
        $this->assertSame(['180.00', '120.00', '25.00'], [$itens[$primeira]['quantidade_hoje'], $itens[$segunda]['quantidade_hoje'], $itens[$terceira]['quantidade_hoje']]);
        $this->assertSame(['frasco', 'frasco', 'dose'], [$itens[$primeira]['unidade'], $itens[$segunda]['unidade'], $itens[$terceira]['unidade']]);

        foreach ([$terceira, $segunda, $primeira] as $compra) {
            $saldo = (float) $this->insumoDe('Vacina contra aftosa')->quantidade;
            $this->auth()->postJson("/api/compras-insumo/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => "pdt-a2-3-desfaz-{$compra}"])->assertStatus(201);
            $this->assertEqualsWithDelta((float) $itens[$compra]['quantidade_hoje'], $saldo - (float) $this->insumoDe('Vacina contra aftosa')->quantidade, 0.001);
        }
    }

    public function test_lista_de_compras_de_insumo_nao_traz_a_unidade_nem_a_quantidade_de_outra_fazenda(): void
    {
        $this->comprarOk([['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'saco'], 'quantidade' => 8, 'valor_unitario' => 21]], '2026-12-01', 'pdt-a2-4a');
        $titular = Titular::create(['documento' => '99888777000155', 'tipo_documento' => 'cnpj']);
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha', 'titular_id' => $titular->id])->id;
        $outroDono = app(AuthService::class)->registrar('Otavio', 'otavio@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $outroDono->id, 'fazenda_id' => $outra, 'papel' => 'dono']);
        $tokenOutro = Usuario::where('email', 'otavio@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $fornecedorOutro = $this->fornecedorNovo('Casa Vizinha', $outra);
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$tokenOutro}")->postJson('/api/compras-insumo', [
            'fazenda_id' => $outra, 'fornecedor_id' => $fornecedorOutro, 'data_compra' => '2026-12-02', 'chave_idempotencia' => 'pdt-a2-4b',
            'itens' => [['insumo_novo' => ['nome' => 'Cal', 'unidade' => 'frasco'], 'quantidade' => 77, 'valor_unitario' => 5]],
        ])->assertStatus(201);
        $calOutra = Insumo::where('fazenda_id', $outra)->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$tokenOutro}")->postJson("/api/insumos/{$calOutra->id}/conversao", [
            'fazenda_id' => $outra, 'unidade_nova' => 'dose', 'quantidade_por_embalagem' => 7, 'embalagem' => 'frasco', 'embalagem_plural' => 'frascos', 'chave_idempotencia' => 'pdt-a2-4-conv',
        ])->assertStatus(201);

        app('auth')->forgetGuards();
        $r = $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}")->assertOk();

        $r->assertJsonCount(1, 'compras');
        $r->assertJsonPath('compras.0.itens.0.unidade', 'saco');
        $r->assertJsonPath('compras.0.itens.0.quantidade_hoje', '8.00');
    }

    public function test_lista_de_compras_de_insumo_faz_o_mesmo_numero_de_consultas_para_2_e_para_8_insumos(): void
    {
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->auth()->getJson("/api/compras-insumo?fazenda_id={$this->fazenda}")->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $nova = function (int $i): void {
            $this->comprarOk([['insumo_novo' => ['nome' => "Insumo {$i}", 'unidade' => 'frasco'], 'quantidade' => 10 + $i, 'valor_unitario' => 3 + $i]], '2026-12-01', "pdt-a2-5-{$i}");
            $this->converterEmDoses($this->insumoDe("Insumo {$i}")->id, "pdt-a2-5-conv-{$i}", 2 + $i)->assertStatus(201);
        };
        $nova(1);
        $nova(2);
        $consultas(); // a primeira chamada abre a sessão do token
        $com2 = $consultas();
        foreach (range(3, 8) as $i) {
            $nova($i);
        }

        $this->assertSame($com2, $consultas(), 'oito insumos fazem o mesmo número de consultas que dois');
    }
}
