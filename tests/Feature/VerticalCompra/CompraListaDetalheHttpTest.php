<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\CompraService;
use App\Services\MorteService;
use App\Services\NegociacaoService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use App\Support\GruposDeAnimais;
use App\Support\HojeDaFazenda;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CongelaNaNoiteDeBrasilia;
use Tests\TestCase;

/**
 * Etapa 1c (DA16 a DA23): a lista de compras com fornecedor, quantidade e
 * origem, e o detalhe da compra com os animais e a situação de hoje de cada
 * um. Só leitura. Valores diferentes por animal, para um erro de troca de
 * animal não passar escondido.
 */
class CompraListaDetalheHttpTest extends TestCase
{
    use CongelaNaNoiteDeBrasilia;
    use RefreshDatabase;

    private int $fazendaA;

    private int $fazendaB;

    private int $fazendaC;

    private int $donoA;

    private int $donoB;

    private string $tokenA;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        $titularAC = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titularAC->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $titularB = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titularB->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        $this->fazendaA = Fazenda::create(['nome' => 'Fazenda Ribeirão A', 'estado' => 'MT', 'titular_id' => $titularAC->id])->id;
        $this->fazendaC = Fazenda::create(['nome' => 'Fazenda Terra Roxa C', 'estado' => 'MT', 'titular_id' => $titularAC->id])->id;
        $this->fazendaB = Fazenda::create(['nome' => 'Fazenda Serra Azul', 'estado' => 'GO', 'titular_id' => $titularB->id])->id;

        $donoA = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123');
        $donoB = app(AuthService::class)->registrar('Beto', 'beto@x.com', null, 'senha123');
        $this->donoA = $donoA->id;
        $this->donoB = $donoB->id;
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaC, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->donoB, 'fazenda_id' => $this->fazendaB, 'papel' => 'dono']);
        $this->tokenA = Usuario::where('email', 'ana@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $this->tokenB = Usuario::where('email', 'beto@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // Duas fazendas no mesmo teste: o guard guarda o usuário da requisição anterior.
    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    /** @return array{0:Compra,1:array<int,Animal>} */
    private function compraDireta(array $valores, string $data, string $fornecedor, string $chave): array
    {
        $r = app(CompraService::class)->registrar(
            $this->donoA, $this->fazendaA, Fornecedor::create(['nome' => $fornecedor])->id, $valores, $data, $chave
        );

        return [$r['compra'], $r['animais']];
    }

    private function contaPendente(int $fazenda, string $direcao, float $valor, string $nome): FormaPagamento
    {
        if ($direcao === 'a_pagar') {
            $origem = Compra::create([
                'fazenda_id' => $fazenda, 'fornecedor_id' => Fornecedor::create(['nome' => 'Cerealista '.uniqid()])->id,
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
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => $nome, 'unidade' => 'dinheiro',
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
    }

    /**
     * Compra do Marketplace de 3 animais por R$ 10.000,01, da B para a A.
     *
     * @return array{0:Compra,1:array<int,Animal>} a compra da A e os animais da B
     */
    private function compraDoMarketplace(): array
    {
        $animaisB = collect([2137.00, 2311.00, 2459.00])->map(fn ($custo) => Animal::create([
            'fazenda_id' => $this->fazendaB, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
        ]))->all();
        $anuncio = Anuncio::create(['fazenda_id' => $this->fazendaB, 'preco_total' => 10500.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach(collect($animaisB)->pluck('id')->all());

        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($this->donoA, $anuncio->id, $this->fazendaA, 10000.01, 'neg-detalhe')['negociacao'];
        $servico->aceitar($this->donoB, $negociacao->id);
        $servico->confirmarVendedor($this->donoB, $negociacao->id);
        $servico->confirmarComprador($this->donoA, $negociacao->id);

        return [Compra::findOrFail($negociacao->fresh()->compra_id), $animaisB];
    }

    public function test_lista_traz_fornecedor_quantidade_e_origem_na_ordem_da_data(): void
    {
        [$direta] = $this->compraDireta([2310, 1870, 3045, 2620], '2026-11-20 09:00:00', 'Casa do Gado', 'direta-1');

        Carbon::setTestNow('2026-11-22 09:00:00');
        $forma = $this->contaPendente($this->fazendaA, 'a_receber', 3180, 'Parcela do bezerro');
        $this->como($this->tokenA)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie'])->assertOk();
        $recebida = Compra::where('chave_idempotencia', "forma-pagamento-{$forma->id}:recebimento")->sole();

        Carbon::setTestNow('2026-11-25 09:00:00');
        [$marketplace] = $this->compraDoMarketplace();

        $r = $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk();

        $this->assertSame([$marketplace->id, $recebida->id, $direta->id], array_column($r->json('compras'), 'id'));
        $r->assertJsonPath('compras.0.fornecedor.nome', 'Fazenda Serra Azul');
        $r->assertJsonPath('compras.0.quantidade_animais', 3);
        $r->assertJsonPath('compras.0.origem', 'marketplace');
        $r->assertJsonPath('compras.0.valor_total', '10000.01');
        $r->assertJsonPath('compras.1.fornecedor.nome', 'Animal recebido em pagamento');
        $r->assertJsonPath('compras.1.quantidade_animais', 1);
        $r->assertJsonPath('compras.1.origem', 'pagamento_em_animal');
        $r->assertJsonPath('compras.1.valor_total', '3180.00');
        $r->assertJsonPath('compras.2.fornecedor.nome', 'Casa do Gado');
        $r->assertJsonPath('compras.2.quantidade_animais', 4);
        $r->assertJsonPath('compras.2.origem', 'direta');
        $r->assertJsonPath('compras.2.valor_total', '9845.00');
        foreach ([0, 1, 2] as $i) {
            $r->assertJsonPath("compras.{$i}.fornecedor", ['id' => $r->json("compras.{$i}.fornecedor.id"), 'nome' => $r->json("compras.{$i}.fornecedor.nome")]);
            $r->assertJsonMissingPath("compras.{$i}.fornecedor.fazenda_id");
        }
    }

    public function test_detalhe_da_compra_direta_mostra_o_valor_pago_e_a_situacao_de_hoje_de_cada_animal(): void
    {
        [$compra, $animais] = $this->compraDireta([2310, 1870, 3045, 2620], '2026-11-20 09:00:00', 'Casa do Gado', 'direta-2');
        $servicoVenda = app(VendaService::class);

        $venda = $servicoVenda->registrar($this->donoA, $this->fazendaA, [$animais[1]->id], 2100, '2026-11-25 10:00:00', 'venda-1870')['venda'];
        app(MorteService::class)->registrar($this->donoA, $this->fazendaA, [$animais[2]->id], 'raio', '2026-11-26 08:00:00', 'morte-3045');
        $forma = $this->contaPendente($this->fazendaA, 'a_pagar', 2750, 'Parcela do trator');
        $this->como($this->tokenA)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $animais[3]->id])->assertOk();
        $vendaDoTrator = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();

        [$compra2, $animais2] = $this->compraDireta([1990], '2026-11-21 09:00:00', 'Sítio Pedra Branca', 'direta-3');
        app(TransferenciaFazendaService::class)->transferir($this->donoA, $this->fazendaA, $this->fazendaC, [$animais2[0]->id], 'transf-1990');

        $r = $this->como($this->tokenA)->getJson("/api/compras/{$compra->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r->assertJsonPath('compra.id', $compra->id);
        $r->assertJsonPath('compra.valor_total', '9845.00');
        $r->assertJsonPath('compra.fornecedor.nome', 'Casa do Gado');
        $r->assertJsonPath('compra.origem', 'direta');
        $this->assertSame(
            [$animais[0]->id, $animais[1]->id, $animais[2]->id, $animais[3]->id],
            array_column($r->json('compra.animais'), 'id')
        );
        $this->assertSame(['2310.00', '1870.00', '3045.00', '2620.00'], array_column($r->json('compra.animais'), 'valor_pago'));

        $r->assertJsonPath('compra.animais.0.situacao.tipo', 'no_rebanho');
        $r->assertJsonPath('compra.animais.0.situacao.venda_id', null);

        $r->assertJsonPath('compra.animais.1.situacao.tipo', 'vendido');
        $r->assertJsonPath('compra.animais.1.situacao.data', '2026-11-25');
        $r->assertJsonPath('compra.animais.1.situacao.venda_id', $venda->id);
        $r->assertJsonPath('compra.animais.1.situacao.canal', 'direta');
        $r->assertJsonPath('compra.animais.1.situacao.comprador', null);

        $r->assertJsonPath('compra.animais.2.situacao.tipo', 'morto');
        $r->assertJsonPath('compra.animais.2.situacao.data', '2026-11-26');

        $r->assertJsonPath('compra.animais.3.situacao.tipo', 'vendido');
        $r->assertJsonPath('compra.animais.3.situacao.venda_id', $vendaDoTrator->id);
        $r->assertJsonPath('compra.animais.3.situacao.canal', 'pagamento_em_animal');

        $r2 = $this->como($this->tokenA)->getJson("/api/compras/{$compra2->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $r2->assertJsonPath('compra.animais.0.valor_pago', '1990.00');
        $r2->assertJsonPath('compra.animais.0.situacao.tipo', 'transferido');
        $r2->assertJsonPath('compra.animais.0.situacao.data', HojeDaFazenda::de($this->fazendaA)->data());
        $r2->assertJsonPath('compra.animais.0.situacao.destino', 'Fazenda Terra Roxa C');
    }

    public function test_detalhe_da_compra_do_marketplace_nao_traz_nada_do_vendedor_alem_do_nome(): void
    {
        [$compra, $animaisB] = $this->compraDoMarketplace();
        $idsCriadosNaA = Animal::where('fazenda_id', $this->fazendaA)->orderBy('id')->pluck('id')->all();

        $r = $this->como($this->tokenA)->getJson("/api/compras/{$compra->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r->assertJsonPath('compra.fornecedor.nome', 'Fazenda Serra Azul');
        $r->assertJsonPath('compra.origem', 'marketplace');
        $r->assertJsonPath('compra.valor_total', '10000.01');
        $this->assertSame(['3333.34', '3333.34', '3333.33'], array_column($r->json('compra.animais'), 'valor_pago'));
        $this->assertSame($idsCriadosNaA, array_column($r->json('compra.animais'), 'id'));
        $this->assertSame([], array_intersect(array_column($r->json('compra.animais'), 'id'), array_map(fn ($a) => $a->id, $animaisB)));
        foreach ($r->json('compra.animais') as $animal) {
            $this->assertSame('no_rebanho', $animal['situacao']['tipo']);
            $this->assertNull($animal['lote_id']);
            // DA12 (etapa 2): mae_id e crias só existem dentro da mesma compra; a mãe do vendedor não vaza.
            $this->assertNull($animal['mae_id']);
            $this->assertSame([], $animal['crias']);
        }

        $r->assertJsonMissingPath('compra.fornecedor.fazenda_id');
        $corpo = $r->getContent();
        foreach (['2137.00', '2311.00', '2459.00', '2137', '2311', '2459'] as $custoDoVendedor) {
            $this->assertStringNotContainsString($custoDoVendedor, $corpo, "custo do vendedor {$custoDoVendedor} vazou");
        }
        foreach (['negociacao', 'anuncio', 'custo_aquisicao', 'compra_id', 'fazenda_id'] as $chave) {
            $this->assertStringNotContainsString($chave, $corpo, "chave {$chave} não pode aparecer");
        }
    }

    public function test_recusas_entre_as_duas_fazendas_da_mesma_negociacao_e_id_inexistente(): void
    {
        [$compraDaA] = $this->compraDoMarketplace();

        // a B (vendedora) pede a compra da A dizendo que é da B
        $r = $this->como($this->tokenB)->getJson("/api/compras/{$compraDaA->id}?fazenda_id={$this->fazendaB}")->assertStatus(422);
        $mensagemDeOutraFazenda = $r->json('mensagem');
        $this->assertSame("Compra #{$compraDaA->id} não encontrada nesta fazenda.", $mensagemDeOutraFazenda);
        $r->assertJsonMissingPath('compra');
        $this->assertStringNotContainsString('Serra Azul', $r->getContent());
        $this->assertStringNotContainsString('3333', $r->getContent());

        // a B pedindo com a fazenda da A: sem relação
        $r = $this->como($this->tokenB)->getJson("/api/compras/{$compraDaA->id}?fazenda_id={$this->fazendaA}")->assertStatus(422);
        $this->assertSame('Fazenda não encontrada.', $r->json('mensagem'));
        $this->assertSame('fazenda_nao_encontrada', $r->json('codigo'));
        $r->assertJsonMissingPath('compra');

        // id que não existe: a mesma resposta de "é de outra fazenda"
        $inexistente = $compraDaA->id + 1000;
        $r = $this->como($this->tokenB)->getJson("/api/compras/{$inexistente}?fazenda_id={$this->fazendaB}")->assertStatus(422);
        $this->assertSame("Compra #{$inexistente} não encontrada nesta fazenda.", $r->json('mensagem'));
        $r->assertJsonMissingPath('compra');

        // a lista da A continua fechada para a B
        $this->como($this->tokenB)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertStatus(422);
    }

    public function test_detalhe_exige_chave_de_acesso(): void
    {
        [$compra] = $this->compraDireta([1500], '2026-11-20 09:00:00', 'Casa do Gado', 'direta-sem-token');

        app('auth')->forgetGuards();
        $this->getJson("/api/compras/{$compra->id}?fazenda_id={$this->fazendaA}")->assertStatus(401);
    }

    // PDT-A1 (DPT6): os animais de cada compra na lista, por número crescente, com a categoria de hoje.

    /** @param  array<int, array<string, mixed>>  $grupos */
    private function compraDeGrupos(int $fazenda, int $dono, array $grupos, string $data, string $chave): Compra
    {
        return app(CompraService::class)->registrar(
            $dono, $fazenda, Fornecedor::create(['nome' => 'Fornecedor '.$chave])->id, GruposDeAnimais::paraCompra($grupos), $data, $chave
        )['compra'];
    }

    public function test_lista_traz_os_animais_de_cada_compra_por_numero_com_sexo_e_categoria(): void
    {
        $tres = $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => 2310.10],
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'bezerro', 'preco_por_cabeca' => 1870.20],
        ], '2026-11-20 09:00:00', 'animais-3');
        $um = $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'jovem', 'preco_por_cabeca' => 3045.30],
        ], '2026-11-21 09:00:00', 'animais-1');
        $quatro = $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 3, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => 2620.40],
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'preco_por_cabeca' => 9100.50],
        ], '2026-11-22 09:00:00', 'animais-4');

        $r = $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk();

        $compras = collect($r->json('compras'))->keyBy('id');
        foreach ([$tres, $um, $quatro] as $compra) {
            $esperado = Animal::whereIn('id', DB::table('compra_itens')->where('compra_id', $compra->id)->pluck('animal_id'))
                ->orderBy('id')->get(['id', 'sexo', 'categoria'])->map(fn ($a) => ['id' => $a->id, 'sexo' => $a->sexo, 'categoria' => $a->categoria])->all();
            $this->assertSame($esperado, $compras[$compra->id]['animais']);
            $this->assertCount($compras[$compra->id]['quantidade_animais'], $compras[$compra->id]['animais']);
        }
        $this->assertSame(['femea', 'femea', 'macho'], array_column($compras[$tres->id]['animais'], 'sexo'));
        $this->assertSame(['adulto', 'adulto', 'bezerro'], array_column($compras[$tres->id]['animais'], 'categoria'));
        $this->assertSame([['sexo' => 'a_sexar', 'categoria' => 'jovem']], array_map(fn ($a) => ['sexo' => $a['sexo'], 'categoria' => $a['categoria']], $compras[$um->id]['animais']));
        $this->assertSame(['jovem', 'jovem', 'jovem', 'reprodutor'], array_column($compras[$quatro->id]['animais'], 'categoria'));
        $ids = array_column($compras[$quatro->id]['animais'], 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertSame(array_keys($compras[$tres->id]['animais'][0]), ['id', 'sexo', 'categoria']);
    }

    public function test_compra_desfeita_traz_os_animais_dela_com_a_categoria_de_hoje(): void
    {
        $compra = $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'bezerro', 'preco_por_cabeca' => 1740.70],
        ], '2026-11-20 09:00:00', 'animais-desfeita');
        $ids = DB::table('compra_itens')->where('compra_id', $compra->id)->orderBy('animal_id')->pluck('animal_id')->all();
        Animal::whereKey($ids[0])->update(['categoria' => 'jovem']);

        $this->como($this->tokenA)->postJson("/api/compras/{$compra->id}/desfazer", ['fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'desfaz-animais'])->assertStatus(201);

        $r = $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk();
        $r->assertJsonPath('compras.0.id', $compra->id);
        $this->assertNotNull($r->json('compras.0.desfeita'));
        $r->assertJsonPath('compras.0.quantidade_animais', 2);
        $this->assertSame([$ids[0], $ids[1]], array_column($r->json('compras.0.animais'), 'id'));
        $this->assertSame(['jovem', 'bezerro'], array_column($r->json('compras.0.animais'), 'categoria'));
    }

    public function test_animais_da_lista_nao_trazem_nada_de_outra_fazenda(): void
    {
        $daA = $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => 2000.10],
        ], '2026-11-20 09:00:00', 'isola-a');
        $daB = $this->compraDeGrupos($this->fazendaB, $this->donoB, [
            ['quantidade' => 4, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => 2500.20],
        ], '2026-11-21 09:00:00', 'isola-b');

        $r = $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk();

        $this->assertSame([$daA->id], array_column($r->json('compras'), 'id'));
        $this->assertCount(1, $r->json('compras.0.animais'));
        $idsB = DB::table('compra_itens')->where('compra_id', $daB->id)->pluck('animal_id')->all();
        $this->assertSame([], array_intersect($idsB, array_column($r->json('compras.0.animais'), 'id')));
        $rb = $this->como($this->tokenB)->getJson("/api/compras?fazenda_id={$this->fazendaB}")->assertOk();
        $this->assertCount(4, $rb->json('compras.0.animais'));

        // Defesa extra: um item que apontasse para um animal da outra fazenda não mostra o sexo nem a categoria dele.
        DB::table('compra_itens')->where('compra_id', $daA->id)->update(['animal_id' => $idsB[0]]);
        $this->assertSame([], $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk()->json('compras.0.animais'));
    }

    public function test_lista_de_compras_faz_o_mesmo_numero_de_consultas_para_3_e_para_12_compras(): void
    {
        $nova = fn (string $chave) => $this->compraDeGrupos($this->fazendaA, $this->donoA, [
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => 2000.00 + strlen($chave)],
        ], '2026-11-20 09:00:00', $chave);
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->como($this->tokenA)->getJson("/api/compras?fazenda_id={$this->fazendaA}")->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        foreach (['c-1', 'c-2', 'c-3'] as $chave) {
            $nova($chave);
        }
        $consultas(); // a primeira chamada abre a sessão do token
        $com3 = $consultas();
        foreach (range(4, 12) as $i) {
            $nova("c-{$i}x");
        }

        $this->assertSame($com3, $consultas(), 'doze compras fazem o mesmo número de consultas que três');
    }
}
