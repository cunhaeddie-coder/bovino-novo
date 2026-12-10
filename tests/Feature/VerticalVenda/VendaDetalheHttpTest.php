<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Lote;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\CompraService;
use App\Services\GtaService;
use App\Services\NegociacaoService;
use App\Services\SeparacaoVendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 1c (DA17 a DA23): o detalhe da venda com os animais vendidos, o custo
 * gravado de cada um, a origem, o canal, o que mudou em cada correção e a
 * situação de hoje. Só leitura. Valores diferentes por animal.
 */
class VendaDetalheHttpTest extends TestCase
{
    use RefreshDatabase;

    private int $fazendaA;

    private int $fazendaB;

    private int $donoA;

    private int $donoB;

    private string $tokenA;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazendaA = $this->fazenda('Sítio Primavera');
        $this->fazendaB = $this->fazenda('Fazenda Serra Azul');
        $this->donoA = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123')->id;
        $this->donoB = app(AuthService::class)->registrar('Beto', 'beto@x.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->donoB, 'fazenda_id' => $this->fazendaB, 'papel' => 'dono']);
        $this->tokenA = Usuario::where('email', 'ana@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $this->tokenB = Usuario::where('email', 'beto@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function fazenda(string $nome): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function animal(int $fazenda, float $custo, array $extra = []): Animal
    {
        return Animal::create(array_merge(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'], $extra));
    }

    private function vender(array $animais, float $valor, string $data, string $chave): Venda
    {
        return app(VendaService::class)->registrar(
            $this->donoA, $this->fazendaA, array_map(fn ($a) => $a->id, $animais), $valor, $data, $chave
        )['venda'];
    }

    private function contaPendente(string $direcao, float $valor, string $nome): FormaPagamento
    {
        if ($direcao === 'a_pagar') {
            $origem = Compra::create([
                'fazenda_id' => $this->fazendaA, 'fornecedor_id' => Fornecedor::create(['nome' => 'Cerealista '.uniqid()])->id,
                'chave_idempotencia' => 'compra-'.uniqid(), 'data_compra' => '2026-01-01', 'valor_total' => 90000,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazendaA, 'compra_id' => $origem->id, 'direcao' => 'a_pagar', 'valor' => 90000]);
        } else {
            $origem = Venda::create([
                'fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'venda-'.uniqid(), 'animal_ids' => [],
                'data_venda' => '2026-01-01 10:00:00', 'valor_bruto' => 90000, 'cpv' => 0, 'deducao_fiscal' => 0,
                'fiscal_e_premissa' => true, 'receita_liquida' => 90000,
            ]);
            $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazendaA, 'venda_id' => $origem->id, 'direcao' => 'a_receber', 'valor' => 90000]);
        }

        return FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => $nome, 'unidade' => 'dinheiro',
            'valor' => $valor, 'data' => '2026-01-10', 'vencimento' => '2026-02-10',
        ]);
    }

    /** @return array{0:Animal,1:Animal,2:Animal,3:Animal,4:Lote} avulso 1250 (comprado), 2640, 3180 e um animal de lote de 3 (5100) */
    private function animaisDaVendaDeQuatro(): array
    {
        $compra = app(CompraService::class)->registrar(
            $this->donoA, $this->fazendaA, Fornecedor::create(['nome' => 'Casa do Gado'])->id, [1250], '2026-11-02 09:00:00', 'compra-1250'
        );
        $comprado = $compra['animais'][0];
        $comprado->update(['raca' => 'Nelore', 'categoria' => 'boi', 'finalidade' => 'corte']);

        $a2640 = $this->animal($this->fazendaA, 2640);
        $a3180 = $this->animal($this->fazendaA, 3180);
        $lote = Lote::create(['fazenda_id' => $this->fazendaA, 'nome' => 'Lote de teste']);
        $doLote = collect([1700.00, 1500.00, 1900.00])->map(fn ($custo) => Animal::create(['fazenda_id' => $this->fazendaA, 'lote_id' => $lote->id, 'custo_aquisicao' => $custo, 'status' => 'ativo']));

        return [$comprado, $a2640, $a3180, $doLote[0], $lote];
    }

    public function test_detalhe_da_venda_direta_traz_custo_lote_e_origem_de_cada_animal(): void
    {
        [$comprado, $a2640, $a3180, $doLote] = $this->animaisDaVendaDeQuatro();
        $venda = $this->vender([$comprado, $a2640, $a3180, $doLote], 9000, '2026-11-15 10:30:00', 'venda-4');

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r->assertJsonPath('venda.id', $venda->id);
        $r->assertJsonPath('venda.valor_bruto', '9000.00');
        $r->assertJsonPath('venda.cpv', '8770.00');
        $r->assertJsonPath('venda.venda_original_id', null);
        $r->assertJsonPath('venda.substituida_por_id', null);
        $r->assertJsonPath('venda.origem.canal', 'direta');
        $r->assertJsonPath('venda.origem.comprador', null);
        $r->assertJsonPath('venda.origem.destino', null);
        $r->assertJsonPath('venda.origem.conta', null);
        $r->assertJsonPath('venda.correcoes', []);
        $this->assertSame([$comprado->id, $a2640->id, $a3180->id, $doLote->id], array_column($r->json('venda.animais'), 'id'));
        $this->assertSame(['1250.00', '2640.00', '3180.00', '1700.00'], array_column($r->json('venda.animais'), 'custo'));
        $this->assertSame([false, false, false, false], array_column($r->json('venda.animais'), 'custo_e_media_do_lote'), 'venda nova: o custo é o do animal, mesmo em lote');

        $r->assertJsonPath('venda.animais.0.categoria', 'boi');
        $r->assertJsonPath('venda.animais.0.raca', 'Nelore');
        $r->assertJsonPath('venda.animais.0.finalidade', 'corte');
        $r->assertJsonPath('venda.animais.0.origem', ['tipo' => 'compra', 'data' => '2026-11-02', 'fornecedor' => 'Casa do Gado']);
        $r->assertJsonPath('venda.animais.1.origem.tipo', 'sem_registro');
        $r->assertJsonPath('venda.animais.1.origem.data', null);
        $r->assertJsonPath('venda.animais.1.origem.fornecedor', null);
        $r->assertJsonPath('venda.animais.3.origem.tipo', 'sem_registro');
        $r->assertJsonPath('venda.animais.3.lote_id', $doLote->lote_id);
        $r->assertJsonPath('venda.animais.0.situacao.tipo', 'vendido');
        $r->assertJsonPath('venda.animais.0.situacao.data', '2026-11-15');
        $r->assertJsonPath('venda.animais.0.situacao.venda_id', $venda->id);
        $r->assertJsonPath('venda.animais.0.situacao.canal', 'direta');
    }

    public function test_venda_antiga_marcada_pela_migracao_diz_que_o_custo_era_a_media_do_lote(): void
    {
        [$comprado, $a2640, $a3180, $doLote] = $this->animaisDaVendaDeQuatro();
        $venda = $this->vender([$comprado, $doLote], 5000, '2026-11-15 10:30:00', 'venda-antiga');
        DB::table('venda_animal')->where('venda_id', $venda->id)->where('animal_id', $doLote->id)->update(['custo_era_media_do_lote' => true]);

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $this->assertSame([false, true], array_column($r->json('venda.animais'), 'custo_e_media_do_lote'));
    }

    public function test_correcao_de_venda_antiga_marcada_continua_dizendo_que_o_custo_era_a_media_do_lote(): void
    {
        [$comprado, , , $doLote] = $this->animaisDaVendaDeQuatro();
        $venda = $this->vender([$comprado, $doLote], 5000, '2026-11-15 10:30:00', 'venda-antiga-2');
        DB::table('venda_animal')->where('venda_id', $venda->id)->where('animal_id', $doLote->id)->update(['custo_era_media_do_lote' => true]);

        $correcao = app(VendaService::class)->corrigir($this->donoA, $venda->id, [$doLote->id], 2500, 'corr-antiga')['correcao'];

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$correcao->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $this->assertSame([$doLote->id], array_column($r->json('venda.animais'), 'id'));
        $this->assertSame([true], array_column($r->json('venda.animais'), 'custo_e_media_do_lote'));
        $this->assertTrue((bool) DB::table('venda_animal')->where('venda_id', $correcao->id)->where('animal_id', $doLote->id)->value('custo_era_media_do_lote'));
    }

    public function test_venda_corrigida_duas_vezes_mostra_o_que_mudou_e_a_situacao_de_hoje_de_quem_voltou(): void
    {
        [$comprado, $a2640, $a3180, $doLote] = $this->animaisDaVendaDeQuatro();
        $v1 = $this->vender([$comprado, $a2640, $a3180, $doLote], 9000, '2026-11-15 10:30:00', 'venda-4');
        $servico = app(VendaService::class);

        $v2 = $servico->corrigir($this->donoA, $v1->id, [$comprado->id, $a2640->id, $doLote->id], 6500, 'corr-1')['correcao'];
        $v3 = $servico->corrigir($this->donoA, $v2->id, [$comprado->id, $a2640->id], 4000, 'corr-2')['correcao'];
        // o animal de 3.180 que voltou é vendido depois, em outra venda
        $outra = $this->vender([$a3180], 3900, '2026-11-30 09:00:00', 'venda-3180');

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$v3->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r->assertJsonPath('venda.valor_bruto', '4000.00');
        $r->assertJsonPath('venda.venda_original_id', $v2->id);
        $r->assertJsonPath('venda.substituida_por_id', null);
        $this->assertSame([$comprado->id, $a2640->id], array_column($r->json('venda.animais'), 'id'));
        $this->assertSame(['1250.00', '2640.00'], array_column($r->json('venda.animais'), 'custo'));

        $correcoes = $r->json('venda.correcoes');
        $this->assertCount(2, $correcoes);
        $this->assertSame(['9000.00', '6500.00'], [$correcoes[0]['valor_bruto_antes'], $correcoes[0]['valor_bruto_depois']]);
        $this->assertSame(['6500.00', '4000.00'], [$correcoes[1]['valor_bruto_antes'], $correcoes[1]['valor_bruto_depois']]);
        $this->assertNotNull($correcoes[0]['em']);
        $this->assertNotNull($correcoes[1]['em']);

        $this->assertSame([$a3180->id], array_column($correcoes[0]['animais_que_sairam'], 'id'));
        $saiu1 = $correcoes[0]['animais_que_sairam'][0];
        $this->assertSame('3180.00', $saiu1['custo']);
        $this->assertFalse($saiu1['custo_e_media_do_lote']);
        $this->assertSame('vendido', $saiu1['situacao']['tipo']);
        $this->assertSame($outra->id, $saiu1['situacao']['venda_id']);
        $this->assertSame('2026-11-30', $saiu1['situacao']['data']);
        $this->assertSame('direta', $saiu1['situacao']['canal']);

        $this->assertSame([$doLote->id], array_column($correcoes[1]['animais_que_sairam'], 'id'));
        $saiu2 = $correcoes[1]['animais_que_sairam'][0];
        $this->assertSame('1700.00', $saiu2['custo']);
        $this->assertFalse($saiu2['custo_e_media_do_lote']);
        $this->assertSame('no_rebanho', $saiu2['situacao']['tipo']);
        $this->assertSame($doLote->lote_id, $saiu2['situacao']['lote_id']);

        // a versão original, pelo id, diz quem a substituiu
        $original = $this->como($this->tokenA)->getJson("/api/vendas/{$v1->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $original->assertJsonPath('venda.substituida_por_id', $v2->id);
        $original->assertJsonPath('venda.valor_bruto', '9000.00');
        $this->assertSame(['1250.00', '2640.00', '3180.00', '1700.00'], array_column($original->json('venda.animais'), 'custo'));
    }

    public function test_venda_do_marketplace_vista_pelo_vendedor_traz_so_o_nome_da_compradora(): void
    {
        $animaisB = collect([2137.00, 2311.00, 2459.00])->map(fn ($c) => $this->animal($this->fazendaB, $c))->all();
        $anuncio = Anuncio::create(['fazenda_id' => $this->fazendaB, 'preco_total' => 10500.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach(array_map(fn ($a) => $a->id, $animaisB));
        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($this->donoA, $anuncio->id, $this->fazendaA, 10000.01, 'neg-venda')['negociacao'];
        $servico->aceitar($this->donoB, $negociacao->id);
        $servico->confirmarVendedor($this->donoB, $negociacao->id);
        $servico->confirmarComprador($this->donoA, $negociacao->id);
        $negociacao = $negociacao->fresh();
        $idsDaCompradora = Animal::where('fazenda_id', $this->fazendaA)->pluck('id')->all();

        $r = $this->como($this->tokenB)->getJson("/api/vendas/{$negociacao->venda_id}?fazenda_id={$this->fazendaB}")->assertOk();

        $r->assertJsonPath('venda.origem.canal', 'marketplace');
        $r->assertJsonPath('venda.origem.comprador', 'Sítio Primavera');
        $r->assertJsonPath('venda.valor_bruto', '10000.01');
        $this->assertSame(['2137.00', '2311.00', '2459.00'], array_column($r->json('venda.animais'), 'custo'));
        $this->assertSame(array_map(fn ($a) => $a->id, $animaisB), array_column($r->json('venda.animais'), 'id'));
        $this->assertSame([], array_intersect($idsDaCompradora, array_column($r->json('venda.animais'), 'id')));
        foreach ($r->json('venda.animais') as $animal) {
            $this->assertSame('vendido', $animal['situacao']['tipo']);
            $this->assertSame('marketplace', $animal['situacao']['canal']);
            $this->assertSame('Sítio Primavera', $animal['situacao']['comprador']);
        }

        $corpo = $r->getContent();
        foreach (['compra_id', 'negociacao', 'anuncio', '3333.34', '3333.33'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $corpo, "{$proibido} do outro lado não pode aparecer");
        }
    }

    public function test_canais_pagamento_em_animal_gta_separacao_e_direta_com_chave_parecida(): void
    {
        // pagamento em animal: conta a pagar paga com um animal de 1.900
        $animalDoTrator = $this->animal($this->fazendaA, 1900);
        $forma = $this->contaPendente('a_pagar', 2750, 'Parcela do trator');
        $this->como($this->tokenA)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $animalDoTrator->id])->assertOk();
        $vendaPagamento = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();

        // GTA concluída
        $animalGta = $this->animal($this->fazendaA, 2210);
        $gta = app(GtaService::class)->registrar($this->donoA, $this->fazendaA, [$animalGta->id], 'Frigorífico Boa Carne', 1, 3500, '2026-11-18 08:00:00', 'gta-1')['gta'];
        $vendaGta = app(GtaService::class)->concluir($this->donoA, $gta->id)['venda'];

        // separação concluída
        $animalSep = $this->animal($this->fazendaA, 2890);
        $sep = app(SeparacaoVendaService::class)->registrar($this->donoA, $this->fazendaA, [$animalSep->id], 4100, '2026-11-19 08:00:00', 'sep-1')['separacao'];
        $vendaSep = app(SeparacaoVendaService::class)->concluir($this->donoA, $sep->id)['venda'];

        // venda direta enviada à mão com a chave de um pagamento, de uma parcela paga em dinheiro
        $outraForma = $this->contaPendente('a_pagar', 1800, 'Parcela da cerca');
        $this->como($this->tokenA)->postJson("/api/formas-pagamento/{$outraForma->id}/liquidar", ['meio' => 'dinheiro'])->assertOk();
        $animalFalso = $this->animal($this->fazendaA, 1450);
        $vendaFalsa = $this->vender([$animalFalso], 2000, '2026-11-20 08:00:00', "forma-pagamento-{$outraForma->id}:especie");

        $ver = fn (Venda $v) => $this->como($this->tokenA)->getJson("/api/vendas/{$v->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r = $ver($vendaPagamento);
        $r->assertJsonPath('venda.origem.canal', 'pagamento_em_animal');
        $r->assertJsonPath('venda.origem.conta', 'Parcela do trator');
        $r->assertJsonPath('venda.animais.0.custo', '1900.00');
        $r->assertJsonPath('venda.animais.0.situacao.canal', 'pagamento_em_animal');

        $r = $ver($vendaGta);
        $r->assertJsonPath('venda.origem.canal', 'gta');
        $r->assertJsonPath('venda.origem.destino', 'Frigorífico Boa Carne');
        $r->assertJsonPath('venda.animais.0.custo', '2210.00');

        $r = $ver($vendaSep);
        $r->assertJsonPath('venda.origem.canal', 'separacao');
        $r->assertJsonPath('venda.animais.0.custo', '2890.00');

        $r = $ver($vendaFalsa);
        $r->assertJsonPath('venda.origem.canal', 'direta');
        $r->assertJsonPath('venda.origem.conta', null);
    }

    public function test_recusas_entre_as_duas_fazendas_e_id_inexistente(): void
    {
        $animalB = $this->animal($this->fazendaB, 2137);
        $vendaB = app(VendaService::class)->registrar($this->donoB, $this->fazendaB, [$animalB->id], 3000, '2026-11-10 10:00:00', 'venda-b')['venda'];

        // sem chave de acesso
        $this->getJson("/api/vendas/{$vendaB->id}?fazenda_id={$this->fazendaB}")->assertStatus(401);

        // a A pede a venda da B dizendo que é da A
        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$vendaB->id}?fazenda_id={$this->fazendaA}")->assertStatus(422);
        $this->assertSame("Venda #{$vendaB->id} não encontrada nesta fazenda.", $r->json('mensagem'));
        $r->assertJsonMissingPath('venda');
        $this->assertStringNotContainsString('2137', $r->getContent());

        // a A pedindo com a fazenda da B: sem relação
        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$vendaB->id}?fazenda_id={$this->fazendaB}")->assertStatus(422);
        $this->assertSame('Fazenda não encontrada.', $r->json('mensagem'));
        $this->assertSame('fazenda_nao_encontrada', $r->json('codigo'));
        $r->assertJsonMissingPath('venda');

        // id inexistente: a mesma resposta de "é de outra fazenda"
        $inexistente = $vendaB->id + 1000;
        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$inexistente}?fazenda_id={$this->fazendaA}")->assertStatus(422);
        $this->assertSame("Venda #{$inexistente} não encontrada nesta fazenda.", $r->json('mensagem'));
    }

    public function test_lista_de_vendas_traz_canal_e_comprador_de_cada_venda_sem_outro_dado_da_compradora(): void
    {
        $servicoVenda = app(VendaService::class);

        $direta = $this->vender([$this->animal($this->fazendaA, 1450)], 2000, '2026-11-10 08:00:00', 'lista-direta');
        $corrigida = $this->vender([$this->animal($this->fazendaA, 1110), $a2 = $this->animal($this->fazendaA, 1220)], 3000, '2026-11-11 08:00:00', 'lista-corrigida');
        $corrigida = $servicoVenda->corrigir($this->donoA, $corrigida->id, [$a2->id], 1500, 'lista-corr')['correcao'];

        $gta = app(GtaService::class)->registrar($this->donoA, $this->fazendaA, [$this->animal($this->fazendaA, 2210)->id], 'Frigorífico Boa Carne', 1, 3500, '2026-11-12 08:00:00', 'lista-gta')['gta'];
        $vendaGta = app(GtaService::class)->concluir($this->donoA, $gta->id)['venda'];

        $sep = app(SeparacaoVendaService::class)->registrar($this->donoA, $this->fazendaA, [$this->animal($this->fazendaA, 2890)->id], 4100, '2026-11-13 08:00:00', 'lista-sep')['separacao'];
        $vendaSep = app(SeparacaoVendaService::class)->concluir($this->donoA, $sep->id)['venda'];

        $forma = $this->contaPendente('a_pagar', 2750, 'Parcela do trator');
        $this->como($this->tokenA)->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie', 'animal_id' => $this->animal($this->fazendaA, 1900)->id])->assertOk();
        $vendaPagamento = Venda::where('chave_idempotencia', "forma-pagamento-{$forma->id}:especie")->sole();

        // Marketplace: a B vende para a A
        $animaisB = collect([2137.00, 2311.00, 2459.00])->map(fn ($c) => $this->animal($this->fazendaB, $c))->all();
        $anuncio = Anuncio::create(['fazenda_id' => $this->fazendaB, 'preco_total' => 10500.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach(array_map(fn ($a) => $a->id, $animaisB));
        $negociador = app(NegociacaoService::class);
        $negociacao = $negociador->propor($this->donoA, $anuncio->id, $this->fazendaA, 10000.01, 'neg-lista')['negociacao'];
        $negociador->aceitar($this->donoB, $negociacao->id);
        $negociador->confirmarVendedor($this->donoB, $negociacao->id);
        $negociador->confirmarComprador($this->donoA, $negociacao->id);
        $vendaMarketplace = Venda::findOrFail($negociacao->fresh()->venda_id);

        $lista = fn (string $token, int $fazenda) => collect(
            $this->como($token)->getJson("/api/vendas?fazenda_id={$fazenda}")->assertOk()->json('vendas')
        )->keyBy('id');

        $daA = $lista($this->tokenA, $this->fazendaA);
        $this->assertSame(['direta', null], [$daA[$direta->id]['canal'], $daA[$direta->id]['comprador']]);
        $this->assertSame(['direta', null], [$daA[$corrigida->id]['canal'], $daA[$corrigida->id]['comprador']]);
        $this->assertSame(['gta', null], [$daA[$vendaGta->id]['canal'], $daA[$vendaGta->id]['comprador']]);
        $this->assertSame(['separacao', null], [$daA[$vendaSep->id]['canal'], $daA[$vendaSep->id]['comprador']]);
        $this->assertSame(['pagamento_em_animal', null], [$daA[$vendaPagamento->id]['canal'], $daA[$vendaPagamento->id]['comprador']]);

        $respostaB = $this->como($this->tokenB)->getJson("/api/vendas?fazenda_id={$this->fazendaB}")->assertOk();
        $daB = collect($respostaB->json('vendas'))->keyBy('id');
        $this->assertSame(['marketplace', 'Sítio Primavera'], [$daB[$vendaMarketplace->id]['canal'], $daB[$vendaMarketplace->id]['comprador']]);

        $corpo = $respostaB->getContent();
        foreach (['compra_id', 'fazenda_compradora', 'negociacao', 'anuncio'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $corpo);
        }
        $this->assertStringNotContainsString('3333', $corpo);
    }
}
