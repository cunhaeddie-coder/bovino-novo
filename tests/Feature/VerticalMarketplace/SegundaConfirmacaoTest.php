<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Compra;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Negociacao;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\NegociacaoService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Etapa 1b, achados A2 e R14 (decisão do produtor de 30/11/2026, "Tudo na 2ª
 * confirmação"): SCHEMA-CONTRATO-MARKETPLACE.md §11. A confirmação de cada
 * lado só grava a confirmação; a venda e a compra nascem juntas, na 2ª.
 */
class SegundaConfirmacaoTest extends TestCase
{
    use RefreshDatabase;

    private int $vendedora;

    private int $compradora;

    private int $joao;

    private int $maria;

    private Animal $animal1;

    private Animal $animal2;

    private Anuncio $anuncio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendedora = $this->fazenda('Fazenda Vendedora');
        $this->compradora = $this->fazenda('Sítio Comprador');
        $this->joao = $this->dono('João', $this->vendedora);
        $this->maria = $this->dono('Maria', $this->compradora);

        // Custos e preço diferentes entre si (nada de 300/300/1000 repetidos).
        $this->animal1 = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 1234.56, 'status' => 'ativo']);
        $this->animal2 = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 777.77, 'status' => 'ativo']);
        $this->anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => 3210.55, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $this->anuncio->animais()->attach([$this->animal1->id, $this->animal2->id]);
    }

    private function fazenda(string $nome): int
    {
        $id = Fazenda::create(['nome' => $nome, 'estado' => 'MT'])->id;
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $id)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return $id;
    }

    private function dono(string $nome, int $fazenda): int
    {
        $usuario = Usuario::create(['nome' => $nome])->id;
        Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

        return $usuario;
    }

    private function aceita(string $chave = 'neg-a', float $preco = 2999.99): Negociacao
    {
        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($this->maria, $this->anuncio->id, $this->compradora, $preco, $chave)['negociacao'];
        $servico->aceitar($this->joao, $negociacao->id);

        return $negociacao->fresh();
    }

    public function test_comprador_confirma_primeiro_e_nada_nasce(): void
    {
        $negociacao = $this->aceita();

        $r = app(NegociacaoService::class)->confirmarComprador($this->maria, $negociacao->id);

        $this->assertFalse($r['reenvio_detectado']);
        $fresca = $negociacao->fresh();
        $this->assertSame('aceita', $fresca->status);
        $this->assertNotNull($fresca->confirmado_comprador_em);
        $this->assertSame($this->maria, (int) $fresca->confirmado_comprador_por);
        $this->assertNull($fresca->venda_id);
        $this->assertNull($fresca->compra_id);
        $this->assertSame(0, Venda::count(), 'nenhuma_venda_na_1a_confirmacao');
        $this->assertSame(0, Compra::count(), 'nenhuma_compra_na_1a_confirmacao');
        $this->assertSame(0, Animal::where('fazenda_id', $this->compradora)->count());
        $this->assertSame('ativo', $this->animal1->fresh()->status);
        $this->assertSame('ativo', $this->anuncio->fresh()->status, 'anuncio_continua_na_vitrine_ate_a_2a');
    }

    public function test_vendedor_confirma_primeiro_tambem_nao_vende_nada(): void
    {
        $negociacao = $this->aceita();

        app(NegociacaoService::class)->confirmarVendedor($this->joao, $negociacao->id);

        $this->assertSame(0, Venda::count());
        $this->assertSame('ativo', $this->animal1->fresh()->status);
        $this->assertSame('ativo', $this->anuncio->fresh()->status);
        $this->assertSame($this->joao, (int) $negociacao->fresh()->confirmado_vendedor_por);
    }

    public function test_segunda_confirmacao_cria_venda_e_compra_juntas_em_qualquer_ordem(): void
    {
        foreach ([['vendedor', 'comprador'], ['comprador', 'vendedor']] as $i => [$primeiro, $segundo]) {
            $anuncio = Anuncio::create(['fazenda_id' => $this->vendedora, 'preco_total' => 900.10 + $i, 'status' => 'ativo', 'publicado_em' => '2026-11-02']);
            $animal = Animal::create(['fazenda_id' => $this->vendedora, 'lote_id' => null, 'custo_aquisicao' => 410.25 + $i, 'status' => 'ativo']);
            $anuncio->animais()->attach($animal->id);

            $servico = app(NegociacaoService::class);
            $n = $servico->propor($this->maria, $anuncio->id, $this->compradora, 850.40 + $i, "ordem-{$i}")['negociacao'];
            $servico->aceitar($this->joao, $n->id);

            $confirma = fn (string $lado) => $lado === 'vendedor'
                ? $servico->confirmarVendedor($this->joao, $n->id)
                : $servico->confirmarComprador($this->maria, $n->id);

            $confirma($primeiro);
            $this->assertNull($n->fresh()->venda_id);
            $r = $confirma($segundo);

            $fresca = $n->fresh();
            $this->assertSame('concluida', $fresca->status);
            $this->assertNotNull($fresca->venda_id);
            $this->assertNotNull($fresca->compra_id);
            $this->assertNotNull($fresca->concluida_em);
            $this->assertSame($fresca->venda_id, $r['venda']->id);
            $this->assertSame($fresca->compra_id, $r['compra']->id);
            $this->assertEqualsWithDelta(850.40 + $i, (float) $r['venda']->valor_bruto, 0.001);
            $this->assertEqualsWithDelta(850.40 + $i, (float) $r['compra']->valor_total, 0.001);
            $this->assertSame('vendido', $animal->fresh()->status);
            $this->assertSame('vendido', $anuncio->fresh()->status);
            $this->assertSame($i + 1, Animal::where('fazenda_id', $this->compradora)->where('status', 'ativo')->count());
        }
    }

    public function test_segunda_confirmacao_depois_do_animal_sair_por_outro_canal_cancela_sem_criar_compra(): void
    {
        $negociacao = $this->aceita('neg-b', 3100.45);
        $servico = app(NegociacaoService::class);
        $servico->confirmarComprador($this->maria, $negociacao->id);

        // O vendedor vende um dos animais pela venda direta.
        app(VendaService::class)->registrar($this->joao, $this->vendedora, [$this->animal1->id], 1450.30, '2026-11-20 10:00:00', 'venda-direta-1');

        $r = $servico->confirmarVendedor($this->joao, $negociacao->id);

        $this->assertTrue($r['cancelada']);
        $fresca = $negociacao->fresh();
        $this->assertSame('cancelada', $fresca->status);
        $this->assertNotNull($fresca->cancelada_em);
        $this->assertNull($fresca->cancelada_por_fazenda_id, 'cancelou_o_sistema');
        $this->assertStringContainsString('saíram do rebanho', (string) $fresca->motivo_cancelamento);
        $this->assertNull($fresca->venda_id);
        $this->assertNull($fresca->compra_id);
        $this->assertSame(0, Compra::count(), 'nenhuma_compra_nasceu');
        $this->assertSame(1, Venda::count(), 'so_a_venda_direta_existe');
        $this->assertSame(0, Animal::where('fazenda_id', $this->compradora)->count());
        $this->assertSame('ativo', $this->animal2->fresh()->status, 'o_outro_animal_nao_foi_tocado');
        $this->assertSame(1, EventoDominio::where('tipo', 'negociacao_cancelada')->count());
    }

    public function test_segunda_confirmacao_do_comprador_tambem_cancela_se_o_animal_saiu(): void
    {
        $negociacao = $this->aceita('neg-c', 2800.20);
        $servico = app(NegociacaoService::class);
        $servico->confirmarVendedor($this->joao, $negociacao->id);

        app(VendaService::class)->registrar($this->joao, $this->vendedora, [$this->animal2->id], 999.99, '2026-11-21 10:00:00', 'venda-direta-2');

        $r = $servico->confirmarComprador($this->maria, $negociacao->id);

        $this->assertTrue($r['cancelada']);
        $this->assertSame('cancelada', $negociacao->fresh()->status);
        $this->assertSame(0, Compra::count());
    }

    public function test_segunda_confirmacao_vendida_cancela_as_outras_negociacoes_do_mesmo_anuncio(): void
    {
        $servico = app(NegociacaoService::class);
        $outraFazenda = $this->fazenda('Fazenda Terceira');
        $pedro = $this->dono('Pedro', $outraFazenda);

        $primeira = $this->aceita('neg-1', 3000.10);
        $segunda = $servico->propor($pedro, $this->anuncio->id, $outraFazenda, 3050.20, 'neg-2')['negociacao'];
        $terceira = $servico->propor($this->maria, $this->anuncio->id, $this->compradora, 2900.30, 'neg-3')['negociacao'];
        $servico->aceitar($this->joao, $terceira->id);

        $servico->confirmarVendedor($this->joao, $primeira->id);
        $servico->confirmarComprador($this->maria, $primeira->id);

        $this->assertSame('concluida', $primeira->fresh()->status);
        foreach ([$segunda, $terceira] as $outra) {
            $fresca = $outra->fresh();
            $this->assertSame('cancelada', $fresca->status);
            $this->assertNull($fresca->cancelada_por_fazenda_id);
            $this->assertStringContainsString('vendido em outra negociação', (string) $fresca->motivo_cancelamento);
        }
        $this->assertSame(2, EventoDominio::where('tipo', 'negociacao_cancelada')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'negociacao_concluida')->count());
    }

    public function test_reenvio_de_cada_lado_nao_cria_nada_nem_cancela(): void
    {
        $negociacao = $this->aceita();
        $servico = app(NegociacaoService::class);

        $servico->confirmarComprador($this->maria, $negociacao->id);
        $reenvio = $servico->confirmarComprador($this->maria, $negociacao->id);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame('aceita', $negociacao->fresh()->status);
        $this->assertSame(0, Venda::count());

        $servico->confirmarVendedor($this->joao, $negociacao->id);
        $reenvio = $servico->confirmarVendedor($this->joao, $negociacao->id);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame(1, Venda::count());
        $this->assertSame(1, Compra::count());
    }

    public function test_usuario_que_perdeu_a_relacao_entre_as_confirmacoes_nao_grava_nada(): void
    {
        $negociacao = $this->aceita();
        $servico = app(NegociacaoService::class);
        $servico->confirmarComprador($this->maria, $negociacao->id);

        // A Maria sai da fazenda compradora antes da 2ª confirmação (do João).
        Papel::where('usuario_id', $this->maria)->delete();

        try {
            $servico->confirmarVendedor($this->joao, $negociacao->id);
            $this->fail('devia recusar: quem confirmou o lado comprador já não tem relação com a fazenda');
        } catch (DomainException) {
            // esperado
        }

        $fresca = $negociacao->fresh();
        $this->assertSame('aceita', $fresca->status);
        $this->assertNull($fresca->confirmado_vendedor_em, 'a_confirmacao_do_vendedor_nao_ficou');
        $this->assertSame(0, Venda::count());
        $this->assertSame(0, Compra::count());
        $this->assertSame('ativo', $this->animal1->fresh()->status);
    }

    public function test_aceitar_recusa_anuncio_indisponivel(): void
    {
        $servico = app(NegociacaoService::class);
        $negociacao = $servico->propor($this->maria, $this->anuncio->id, $this->compradora, 3000.00, 'neg-d')['negociacao'];

        app(VendaService::class)->registrar($this->joao, $this->vendedora, [$this->animal1->id], 1450.30, '2026-11-20 10:00:00', 'venda-direta-3');

        $this->expectException(DomainException::class);
        $servico->aceitar($this->joao, $negociacao->id);
    }

    public function test_fazenda_nao_propoe_no_proprio_anuncio(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('próprio anúncio');

        app(NegociacaoService::class)->propor($this->joao, $this->anuncio->id, $this->vendedora, 3000.00, 'auto');
    }

    public function test_proposta_na_propria_fazenda_nao_grava_negociacao(): void
    {
        try {
            app(NegociacaoService::class)->propor($this->joao, $this->anuncio->id, $this->vendedora, 3000.00, 'auto-2');
        } catch (DomainException) {
        }

        $this->assertSame(0, Negociacao::count());
    }
}
