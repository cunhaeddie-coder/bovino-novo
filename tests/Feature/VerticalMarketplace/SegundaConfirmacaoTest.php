<?php

namespace Tests\Feature\VerticalMarketplace;

use App\Exceptions\FazendaNaoEncontrada;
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
use Laravel\Sanctum\Sanctum;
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

    // --- P12 = (a), 11/12/2026: a confirmação é da fazenda, e quem a fez fica como autor mesmo depois de sair da equipe.

    private function gerente(string $nome, int $fazenda): int
    {
        $usuario = Usuario::create(['nome' => $nome])->id;
        Papel::create(['usuario_id' => $usuario, 'fazenda_id' => $fazenda, 'papel' => 'gerente']);

        return $usuario;
    }

    /** O papel encerrado direto no banco, como no item 4 (a T51 ainda não existe). */
    private function encerrarPapel(int $usuario, int $fazenda, string $motivo): void
    {
        Papel::where('usuario_id', $usuario)->where('fazenda_id', $fazenda)->firstOrFail()
            ->forceFill(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => $motivo])->save();
    }

    public function test_o_gerente_do_vendedor_tirado_depois_de_confirmar_nao_impede_a_conclusao_e_continua_como_autor(): void
    {
        $rui = $this->gerente('Rui Gerente', $this->vendedora);
        $negociacao = $this->aceita('neg-p12-a', 52480.00);
        $servico = app(NegociacaoService::class);

        $servico->confirmarVendedor($rui, $negociacao->id);
        $this->encerrarPapel($rui, $this->vendedora, 'tirado');

        $r = $servico->confirmarComprador($this->maria, $negociacao->id);

        $this->assertArrayNotHasKey('cancelada', $r);
        $fresca = $negociacao->fresh();
        $this->assertSame('concluida', $fresca->status);
        $this->assertSame($rui, (int) $fresca->confirmado_vendedor_por);
        $this->assertEqualsWithDelta(52480.00, (float) $r['venda']->valor_bruto, 0.001);
        $this->assertEqualsWithDelta(52480.00, (float) $r['compra']->valor_total, 0.001);

        $this->assertSame($rui, (int) EventoDominio::where('tipo', 'venda_concluida')->where('fazenda_id', $this->vendedora)->sole()->usuario_id);
        $this->assertSame($this->maria, (int) EventoDominio::where('tipo', 'compra_concluida')->where('fazenda_id', $this->compradora)->sole()->usuario_id);
        $this->assertSame($this->maria, (int) EventoDominio::where('tipo', 'negociacao_concluida')->sole()->usuario_id);

        // A venda mostra o nome de quem confirmou, mesmo tirado da equipe; a compra, o de quem a fez.
        Sanctum::actingAs(Usuario::findOrFail($this->joao), ['*']);
        $this->getJson("/api/vendas/{$r['venda']->id}?fazenda_id={$this->vendedora}")->assertOk()->assertJsonPath('registrado_por', 'Rui Gerente');
        Sanctum::actingAs(Usuario::findOrFail($this->maria), ['*']);
        $this->getJson("/api/compras/{$r['compra']->id}?fazenda_id={$this->compradora}")->assertOk()->assertJsonPath('registrado_por', 'Maria');
    }

    public function test_o_gerente_do_comprador_que_saiu_depois_de_confirmar_nao_impede_a_conclusao_e_continua_como_autor(): void
    {
        $lia = $this->gerente('Lia Gerente', $this->compradora);
        $negociacao = $this->aceita('neg-p12-b', 47315.00);
        $servico = app(NegociacaoService::class);

        $servico->confirmarComprador($lia, $negociacao->id);
        $this->encerrarPapel($lia, $this->compradora, 'saiu');

        $r = $servico->confirmarVendedor($this->joao, $negociacao->id);

        $fresca = $negociacao->fresh();
        $this->assertSame('concluida', $fresca->status);
        $this->assertSame($lia, (int) $fresca->confirmado_comprador_por);
        $this->assertEqualsWithDelta(47315.00, (float) $r['compra']->valor_total, 0.001);

        $this->assertSame($lia, (int) EventoDominio::where('tipo', 'compra_concluida')->where('fazenda_id', $this->compradora)->sole()->usuario_id);
        $this->assertSame($this->joao, (int) EventoDominio::where('tipo', 'venda_concluida')->where('fazenda_id', $this->vendedora)->sole()->usuario_id);
        $this->assertSame('vendido', $this->animal1->fresh()->status);
        $this->assertSame(2, Animal::where('fazenda_id', $this->compradora)->where('status', 'ativo')->count());
    }

    public function test_quem_saiu_ou_foi_tirado_nao_confirma_nem_cancela_mais_nada(): void
    {
        $rui = $this->gerente('Rui Gerente', $this->vendedora);
        $lia = $this->gerente('Lia Gerente', $this->compradora);
        $negociacao = $this->aceita('neg-p12-c', 41890.00);
        $this->encerrarPapel($rui, $this->vendedora, 'tirado');
        $this->encerrarPapel($lia, $this->compradora, 'saiu');
        $antes = [Negociacao::count(), EventoDominio::count(), Venda::count(), Compra::count()];

        $servico = app(NegociacaoService::class);
        foreach ([
            'confirmar (vendedor)' => fn () => $servico->confirmarVendedor($rui, $negociacao->id),
            'confirmar (comprador)' => fn () => $servico->confirmarComprador($lia, $negociacao->id),
            'cancelar (vendedor)' => fn () => $servico->cancelar($rui, $negociacao->id),
            'cancelar (comprador)' => fn () => $servico->cancelar($lia, $negociacao->id),
        ] as $passo => $acao) {
            try {
                $acao();
                $this->fail("{$passo}: devia recusar quem já não está na equipe");
            } catch (FazendaNaoEncontrada) {
                // a recusa uniforme
            }
        }

        $fresca = $negociacao->fresh();
        $this->assertSame('aceita', $fresca->status);
        $this->assertNull($fresca->confirmado_vendedor_em);
        $this->assertNull($fresca->confirmado_comprador_em);
        $this->assertSame($antes, [Negociacao::count(), EventoDominio::count(), Venda::count(), Compra::count()]);
    }

    public function test_o_produtor_do_lado_que_perdeu_quem_confirmou_ainda_cancela_antes_da_segunda_confirmacao(): void
    {
        $rui = $this->gerente('Rui Gerente', $this->vendedora);
        $negociacao = $this->aceita('neg-p12-d', 36725.00);
        $servico = app(NegociacaoService::class);
        $servico->confirmarVendedor($rui, $negociacao->id);
        $this->encerrarPapel($rui, $this->vendedora, 'tirado');

        $r = $servico->cancelar($this->joao, $negociacao->id);

        $this->assertFalse($r['reenvio_detectado']);
        $fresca = $negociacao->fresh();
        $this->assertSame('cancelada', $fresca->status);
        $this->assertSame($this->vendedora, (int) $fresca->cancelada_por_fazenda_id);
        $this->assertSame(0, Venda::count());
        $this->assertSame(0, Compra::count());
        $this->assertSame($this->joao, (int) EventoDominio::where('tipo', 'negociacao_cancelada')->sole()->usuario_id);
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
