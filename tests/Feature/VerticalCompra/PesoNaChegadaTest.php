<?php

namespace Tests\Feature\VerticalCompra;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalPesagem\Concerns\PreparaPesagem;
use Tests\TestCase;

/**
 * Etapa 4, pacote 4 (DE17, LP4, LP5): o peso na chegada pela Nova compra. Cada grupo aceita `peso_chegada` (kg) e `peso_chegada_por`
 * (`total` ou `cabeca`); a compra cria a sessão `chegada` na mesma transação, depois dos animais, com `compra_id`, sem lote, no dia e
 * na hora de `data_compra`. Escrito antes do código (E4-A4.01), tem de falhar no código de hoje.
 *
 * Contrato escolhido (a E4-A4.04 segue):
 *  - o grupo de um animal grava o peso dele, sem a marca `media`; o de mais de um animal é média (INV-021), seja pelo total ou por
 *    cabeça, e o total é dividido por `round(total / quantidade, 2)`;
 *  - com cria ao pé o peso é só das mães (QP1 = A): a cria não ganha pesagem e a divisão é pelas mães;
 *  - o grupo sem peso não tem pesagem; a compra sem nenhum peso não cria sessão;
 *  - a chave da sessão e a de cada pesagem derivam da chave da compra (o formato fica com a E4-A4.04: o teste só confere o começo).
 * Pesos e preços diferentes entre si (R3).
 */
class PesoNaChegadaTest extends TestCase
{
    use PreparaPesagem;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function grupo(int $quantidade, string $preco, array $extra = []): array
    {
        return $extra + ['quantidade' => $quantidade, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $preco];
    }

    private function comprar(array $grupos, string $chave = 'compra-com-peso', string $dia = '2026-12-03'): TestResponse
    {
        return $this->auth()->postJson('/api/compras', [
            'fazenda_id' => $this->fazenda, 'fornecedor_id' => $this->fornecedor, 'data_compra' => $dia,
            'chave_idempotencia' => $chave, 'grupos' => $grupos,
        ]);
    }

    /** @return list<object> as pesagens da sessão de chegada, na ordem do animal */
    private function pesagensDaChegada(): array
    {
        $sessao = DB::table('sessoes_pesagem')->where('modo', 'chegada')->sole();

        return DB::table('pesagens')->where('sessao_pesagem_id', $sessao->id)->orderBy('animal_id')->get()->all();
    }

    private function reais(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    public function test_o_grupo_de_um_animal_grava_o_peso_dele_sem_a_marca_de_media(): void
    {
        $resposta = $this->comprar([$this->grupo(1, '3120.00', ['peso_chegada' => 412.5, 'peso_chegada_por' => 'cabeca'])]);

        $resposta->assertStatus(201);
        $compra = DB::table('compras')->sole();
        $sessao = DB::table('sessoes_pesagem')->sole();
        $this->assertSame('chegada', $sessao->modo);
        $this->assertSame((int) $compra->id, (int) $sessao->compra_id);
        $this->assertNull($sessao->lote_id);
        $this->assertSame($this->usuarioId, (int) $sessao->usuario_id);
        $this->assertNull($sessao->validado_por);
        $this->assertSame('2026-12-03', substr((string) $sessao->data, 0, 10), 'o dia da compra');
        $this->assertStringStartsWith('compra-com-peso', $sessao->chave_idempotencia);

        $animal = (int) DB::table('compra_itens')->where('compra_id', $compra->id)->value('animal_id');
        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(1, $pesagens);
        $this->assertSame($animal, (int) $pesagens[0]->animal_id);
        $this->assertSame('412.50', $this->reais($pesagens[0]->peso));
        $this->assertEquals(0, $pesagens[0]->media, 'um animal só: o peso dele, sem a marca');
        $this->assertSame(substr((string) $compra->data_compra, 0, 19), substr((string) $pesagens[0]->data_pesagem, 0, 19), 'na hora da compra');
        $this->assertStringStartsWith('compra-com-peso', $pesagens[0]->chave_idempotencia);
        $this->assertSame(1, DB::table('eventos_dominio')->where('tipo', 'pesagem_registrada')->count());
    }

    public function test_o_grupo_de_12_por_cabeca_tambem_e_media(): void
    {
        $this->comprar([$this->grupo(12, '2890.00', ['peso_chegada' => 301.75, 'peso_chegada_por' => 'cabeca'])])->assertStatus(201);

        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(12, $pesagens);
        foreach ($pesagens as $p) {
            $this->assertSame('301.75', $this->reais($p->peso));
            $this->assertEquals(1, $p->media, 'INV-021: o "por cabeça" de um grupo de 12 também é uma média');
        }
    }

    public function test_o_grupo_de_12_pelo_total_divide_e_marca_media(): void
    {
        $this->comprar([$this->grupo(12, '2755.50', ['peso_chegada' => 3640, 'peso_chegada_por' => 'total'])])->assertStatus(201);

        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(12, $pesagens);
        foreach ($pesagens as $p) {
            $this->assertSame('303.33', $this->reais($p->peso), 'round(3640 / 12, 2)');
            $this->assertEquals(1, $p->media);
        }
    }

    public function test_um_animal_pelo_total_e_o_proprio_peso_sem_marca(): void
    {
        $this->comprar([$this->grupo(1, '3300.00', ['peso_chegada' => 388.4, 'peso_chegada_por' => 'total'])])->assertStatus(201);

        $pesagens = $this->pesagensDaChegada();
        $this->assertSame('388.40', $this->reais($pesagens[0]->peso));
        $this->assertEquals(0, $pesagens[0]->media);
    }

    public function test_os_grupos_misturados_geram_uma_sessao_e_o_grupo_sem_peso_fica_de_fora(): void
    {
        $this->comprar([
            $this->grupo(1, '3010.00', ['peso_chegada' => 412.5, 'peso_chegada_por' => 'cabeca']),
            $this->grupo(4, '2840.00', ['peso_chegada' => 1500, 'peso_chegada_por' => 'total']),
            $this->grupo(3, '2610.00'),
        ])->assertStatus(201);

        $this->assertSame(1, DB::table('sessoes_pesagem')->count());
        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(5, $pesagens, 'os 3 do grupo sem peso não têm pesagem');
        $this->assertSame(['412.50', '375.00', '375.00', '375.00', '375.00'], array_map(fn ($p) => $this->reais($p->peso), $pesagens));
        $this->assertSame([0, 1, 1, 1, 1], array_map(fn ($p) => (int) $p->media, $pesagens));
        $this->assertSame(8, DB::table('animais')->count());
    }

    public function test_a_compra_sem_peso_nao_cria_sessao(): void
    {
        $this->comprar([$this->grupo(2, '2500.00'), $this->grupo(1, '2650.00')])->assertStatus(201);

        $this->assertSame(0, DB::table('sessoes_pesagem')->count());
        $this->assertSame(0, DB::table('pesagens')->count());
    }

    public function test_com_cria_ao_pe_o_peso_e_so_das_maes(): void
    {
        $cria = ['sexo' => 'a_sexar', 'raca' => 'Nelore', 'preco_por_cabeca' => '1710.00'];
        $this->comprar([[
            'quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4120.00',
            'cria' => $cria, 'peso_chegada' => 3600, 'peso_chegada_por' => 'total',
        ]])->assertStatus(201);

        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(3, $pesagens, 'a cria não ganha pesagem');
        $maes = DB::table('animais')->where('categoria', 'adulto')->pluck('id')->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame($maes, array_map(fn ($p) => (int) $p->animal_id, $pesagens));
        foreach ($pesagens as $p) {
            $this->assertSame('1200.00', $this->reais($p->peso), 'o total dividido pelas 3 mães, e não pelos 6 animais');
            $this->assertEquals(1, $p->media);
        }
    }

    public function test_o_desfazer_da_compra_com_cria_ao_pe_registra_so_as_maes_na_pesagem_desfeita(): void
    {
        $compra = (int) $this->comprar([[
            'quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4135.00',
            'cria' => ['sexo' => 'a_sexar', 'raca' => 'Nelore', 'preco_por_cabeca' => '1725.00'], 'peso_chegada' => 905, 'peso_chegada_por' => 'total',
        ]], 'compra-cria-desfaz')->assertStatus(201)->json('compra.id');
        $maes = DB::table('animais')->where('categoria', 'adulto')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertCount(2, $maes);
        $this->assertSame(4, DB::table('animais')->count(), 'duas mães e duas crias');

        $this->auth()->postJson("/api/compras/{$compra}/desfazer", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfaz-cria'])
            ->assertStatus(201);

        $this->assertSame(4, DB::table('animais')->where('status', 'desfeito')->count(), 'as crias saem com a compra');
        $detalhe = json_decode(DB::table('desfazeres')->where('tipo', 'sessao_pesagem')->sole()->detalhe, true);
        $this->assertSame($maes, $detalhe['animal_ids'], 'a pesagem desfeita lista só quem foi pesado');
        $evento = json_decode(DB::table('eventos_dominio')->where('tipo', 'pesagem_desfeita')->sole()->payload, true);
        $this->assertSame($maes, $evento['animal_ids']);
        $daCompra = json_decode(DB::table('eventos_dominio')->where('tipo', 'compra_desfeita')->sole()->payload, true);
        $this->assertCount(4, $daCompra['animal_ids'], 'a compra desfeita lista as mães e as crias');
    }

    public function test_uma_mae_com_cria_pesa_o_peso_dela_sem_marca(): void
    {
        $this->comprar([[
            'quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'preco_por_cabeca' => '4333.00',
            'cria' => ['sexo' => 'femea', 'raca' => 'Gir', 'preco_por_cabeca' => '1777.00'], 'peso_chegada' => 486.25, 'peso_chegada_por' => 'cabeca',
        ]])->assertStatus(201);

        $pesagens = $this->pesagensDaChegada();
        $this->assertCount(1, $pesagens);
        $this->assertSame('486.25', $this->reais($pesagens[0]->peso));
        $this->assertEquals(0, $pesagens[0]->media);
    }

    public function test_as_recusas_do_peso_na_chegada_no_formato_do_grupo(): void
    {
        $recusa = function (array $grupos, string $frase, string $chave) {
            $animais = DB::table('animais')->count();
            $resposta = $this->comprar($grupos, $chave);
            $resposta->assertStatus(422);
            $resposta->assertJsonPath('mensagem', $frase);
            $this->assertSame($animais, DB::table('animais')->count(), 'a compra não grava');
            $this->assertSame(0, DB::table('compras')->count());
            $this->assertSame(0, DB::table('sessoes_pesagem')->count());
        };
        $ok = $this->grupo(1, '2999.00');

        $recusa([$ok, $this->grupo(2, '2800.00', ['peso_chegada' => 0, 'peso_chegada_por' => 'total'])], 'Grupo 2: o peso na chegada tem de ser maior que zero.', 'r1');
        $recusa([$ok, $this->grupo(2, '2800.00', ['peso_chegada' => -10, 'peso_chegada_por' => 'cabeca'])], 'Grupo 2: o peso na chegada tem de ser maior que zero.', 'r2');
        $recusa([$ok, $this->grupo(2, '2800.00', ['peso_chegada' => 2000.5, 'peso_chegada_por' => 'cabeca'])], 'Grupo 2: o peso por cabeça tem de ser no máximo 2.000 kg.', 'r3');
        $recusa([$ok, $this->grupo(3, '2800.00', ['peso_chegada' => 6001, 'peso_chegada_por' => 'total'])], 'Grupo 2: o peso por cabeça tem de ser no máximo 2.000 kg.', 'r4');
    }

    public function test_o_peso_pede_o_jeito_de_pesar_e_o_limite_de_2000_kg_por_cabeca_passa(): void
    {
        $this->comprar([$this->grupo(1, '2999.00', ['peso_chegada' => 350])], 'sem-por')->assertStatus(422);
        $this->comprar([$this->grupo(1, '2999.00', ['peso_chegada' => 350, 'peso_chegada_por' => 'arroba'])], 'por-errado')->assertStatus(422);
        $this->assertSame(0, DB::table('compras')->count());

        $this->comprar([$this->grupo(2, '2999.00', ['peso_chegada' => 4000, 'peso_chegada_por' => 'total'])], 'limite')->assertStatus(201);
        $this->assertSame('2000.00', $this->reais($this->pesagensDaChegada()[0]->peso));
    }

    public function test_o_reenvio_da_compra_nao_repete_a_sessao(): void
    {
        $grupos = [$this->grupo(2, '2980.00', ['peso_chegada' => 640, 'peso_chegada_por' => 'total'])];
        $this->comprar($grupos, 'compra-reenvio')->assertStatus(201);

        $this->comprar($grupos, 'compra-reenvio')->assertStatus(200);

        $this->assertSame(1, DB::table('sessoes_pesagem')->count());
        $this->assertSame(2, DB::table('pesagens')->count());
    }

    public function test_a_chegada_aparece_na_lista_como_sessao_de_compra_sem_lote(): void
    {
        $this->comprar([$this->grupo(2, '2980.00', ['peso_chegada' => 640, 'peso_chegada_por' => 'total'])])->assertStatus(201);

        $lista = $this->auth()->getJson("/api/pesagens?fazenda_id={$this->fazenda}")->assertStatus(200);

        $lista->assertJsonPath('sessoes.0.modo', 'chegada');
        $lista->assertJsonPath('sessoes.0.lote', null);
        $lista->assertJsonPath('sessoes.0.compra.fornecedor', 'Agropecuária Boa Vista');
        $lista->assertJsonPath('sessoes.0.compra.id', (int) DB::table('compras')->value('id'));
    }
}
