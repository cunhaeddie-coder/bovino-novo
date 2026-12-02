<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\CompraService;
use App\Services\NegociacaoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\VerticalFormaPagamento\Concerns\PreparaTroca;
use Tests\TestCase;

/**
 * Etapa 2, item 3 (DA9 e DA12): a origem "comprado" e os atributos do animal
 * nos outros caminhos da Compra (Marketplace, receber com animal), e as leituras
 * do detalhe da compra e da venda. Valores diferentes por animal.
 */
class OrigemEAtributosNaCompraTest extends TestCase
{
    use PreparaTroca;
    use RefreshDatabase;

    private function fazendaComTitular(string $nome): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
    }

    /** @return array{0:int,1:string} usuário e token, dono da fazenda */
    private function dono(string $email, int $fazenda): array
    {
        $usuario = app(AuthService::class)->registrar('Dono '.$email, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

        return [$usuario->id, Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken];
    }

    public function test_marketplace_copia_sexo_categoria_e_raca_de_cada_animal_e_grava_comprado(): void
    {
        $vendedora = $this->fazendaComTitular('Fazenda Vendedora');
        $compradora = $this->fazendaComTitular('Sítio Comprador');
        [$joao] = $this->dono('joao@x.com', $vendedora);
        [$maria] = $this->dono('maria@x.com', $compradora);

        $vaca = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 2137.00, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'tipo_origem' => 'patrimonio_inicial']);
        $boi = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 2311.00, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Angus']);
        $sem = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 2459.00, 'status' => 'ativo']);
        $anuncio = Anuncio::create(['fazenda_id' => $vendedora, 'preco_total' => 10500.00, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $anuncio->animais()->attach([$vaca->id, $boi->id, $sem->id]);

        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($maria, $anuncio->id, $compradora, 10000.01, 'neg-atributos')['negociacao'];
        $servico->aceitar($joao, $negociacao->id);
        $servico->confirmarVendedor($joao, $negociacao->id);
        $servico->confirmarComprador($maria, $negociacao->id);

        $compra = Compra::findOrFail($negociacao->fresh()->compra_id);
        $novos = CompraItem::where('compra_id', $compra->id)->orderBy('id')->get()
            ->map(fn ($i) => Animal::findOrFail($i->animal_id));

        $this->assertCount(3, $novos);
        $this->assertSame($compradora, $novos[0]->fazenda_id);
        $this->assertSame(['femea', 'adulto', 'Nelore'], [$novos[0]->sexo, $novos[0]->categoria, $novos[0]->raca]);
        $this->assertSame(['macho', 'reprodutor', 'Angus'], [$novos[1]->sexo, $novos[1]->categoria, $novos[1]->raca]);
        $this->assertSame(['a_sexar', null, null], [$novos[2]->sexo, $novos[2]->categoria, $novos[2]->raca]);
        foreach ($novos as $novo) {
            $this->assertSame('comprado', $novo->tipo_origem, 'a origem é comprado, não a do animal do vendedor');
        }
        $this->assertSame(
            ['3333.34', '3333.34', '3333.33'],
            $novos->map(fn ($a) => number_format((float) $a->custo_aquisicao, 2, '.', ''))->all()
        );
    }

    public function test_receber_com_animal_entra_comprado_a_sexar_e_sem_categoria(): void
    {
        [$fazenda, , $token] = $this->fazendaComDono('recebe@x.com');
        $p = $this->parcela($fazenda, 'a_receber', 3180, 'Venda a prazo');

        $this->liquidar($token, $p->id, ['meio' => 'especie', 'valor_animal' => 3420.00, 'acerto_diferenca' => 'dinheiro'])->assertOk();

        $compra = $this->compraDaTroca($p);
        $animal = Animal::findOrFail(CompraItem::where('compra_id', $compra->id)->sole()->animal_id);
        $this->assertSame('comprado', $animal->tipo_origem);
        $this->assertSame('a_sexar', $animal->sexo);
        $this->assertNull($animal->categoria);
        $this->assertNull($animal->raca);
        $this->assertEqualsWithDelta(3420.00, (float) $animal->custo_aquisicao, 0.001);
    }

    public function test_detalhe_da_compra_traz_sexo_mae_e_crias_e_o_da_venda_traz_o_sexo(): void
    {
        $fazenda = $this->fazendaComTitular('Fazenda Detalhe');
        [$usuario, $token] = $this->dono('detalhe@x.com', $fazenda);
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;

        $r = app(CompraService::class)->registrar($usuario, $fazenda, $fornecedor, [
            ['valor' => '4210.10', 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'mae_indice' => null],
            ['valor' => '1790.30', 'sexo' => 'macho', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'mae_indice' => 0],
            ['valor' => '2650.75', 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => null, 'mae_indice' => null],
            2999.99,
        ], '2026-12-01', 'detalhe-1');
        [$mae, $cria, $jovem, $solto] = $r['animais'];

        $resposta = $this->como($token)->getJson("/api/compras/{$r['compra']->id}?fazenda_id={$fazenda}")->assertOk();
        $porId = collect($resposta->json('compra.animais'))->keyBy('id');

        $this->assertSame('femea', $porId[$mae->id]['sexo']);
        $this->assertNull($porId[$mae->id]['mae_id']);
        $this->assertSame([$cria->id], $porId[$mae->id]['crias']);
        $this->assertSame('macho', $porId[$cria->id]['sexo']);
        $this->assertSame($mae->id, $porId[$cria->id]['mae_id']);
        $this->assertSame([], $porId[$cria->id]['crias']);
        $this->assertSame('macho', $porId[$jovem->id]['sexo']);
        $this->assertNull($porId[$jovem->id]['mae_id']);
        $this->assertSame('a_sexar', $porId[$solto->id]['sexo']);
        $this->assertSame([], $porId[$solto->id]['crias']);

        $venda = app(VendaService::class)->registrar($usuario, $fazenda, [$mae->id, $solto->id], 9000.00, '2026-12-05 10:00:00', 'venda-detalhe')['venda'];
        $vendaJson = $this->como($token)->getJson("/api/vendas/{$venda->id}?fazenda_id={$fazenda}")->assertOk();
        $sexos = collect($vendaJson->json('venda.animais'))->pluck('sexo', 'id')->all();
        $this->assertSame([$mae->id => 'femea', $solto->id => 'a_sexar'], $sexos);
    }

    public function test_mae_de_outra_compra_nao_aparece_como_mae_no_detalhe(): void
    {
        $fazenda = $this->fazendaComTitular('Fazenda Outra');
        [$usuario, $token] = $this->dono('outra@x.com', $fazenda);
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;
        $primeira = app(CompraService::class)->registrar($usuario, $fazenda, $fornecedor, [1234.56], '2026-12-01', 'c-1');
        $segunda = app(CompraService::class)->registrar($usuario, $fazenda, $fornecedor, [987.65], '2026-12-02', 'c-2');
        $segunda['animais'][0]->update(['mae_id' => $primeira['animais'][0]->id]);

        $json = $this->como($token)->getJson("/api/compras/{$segunda['compra']->id}?fazenda_id={$fazenda}")->assertOk();
        $this->assertNull($json->json('compra.animais.0.mae_id'));

        $json = $this->como($token)->getJson("/api/compras/{$primeira['compra']->id}?fazenda_id={$fazenda}")->assertOk();
        $this->assertSame([], $json->json('compra.animais.0.crias'));
    }

    public function test_listar_animais_por_origem_comprado_acha_os_comprados(): void
    {
        $fazenda = $this->fazendaComTitular('Fazenda Filtro');
        [$usuario, $token] = $this->dono('filtro@x.com', $fazenda);
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;
        $r = app(CompraService::class)->registrar($usuario, $fazenda, $fornecedor, [1500.10, 1700.20], '2026-12-01', 'filtro-1');
        $nascido = Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 0, 'status' => 'ativo', 'tipo_origem' => 'nascido_na_fazenda']);
        Animal::create(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 800, 'status' => 'ativo']);

        $ids = collect($this->como($token)->getJson("/api/animais?fazenda_id={$fazenda}&tipo_origem=comprado")->assertOk()->json('animais'))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame(collect($r['animais'])->pluck('id')->sort()->values()->all(), $ids);
        $this->assertNotContains($nascido->id, $ids);
    }
}
