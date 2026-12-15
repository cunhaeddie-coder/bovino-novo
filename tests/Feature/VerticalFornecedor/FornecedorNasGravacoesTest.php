<?php

namespace Tests\Feature\VerticalFornecedor;

use App\Models\Animal;
use App\Models\Anuncio;
use App\Models\Arrendamento;
use App\Models\Compra;
use App\Models\CompraInsumo;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Kyc;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\NegociacaoService;
use DomainException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DA3 da etapa "fornecedor por fazenda". Quem usa qual fornecedor:
 * - pela rota (POST /api/compras, /api/compras-insumo, /api/arrendamentos) só
 *   vale o fornecedor da fazenda do pedido e ativo; qualquer outro recebe a
 *   mesma resposta 422, sem revelar que existe;
 * - pelo serviço (Marketplace e receber com animal chamam o CompraService por
 *   dentro) vale o da fazenda ativo ou o que não tem dono (genérico, ponte,
 *   geral antigo); o de outra fazenda e o arquivado são recusados;
 * - fornecedor apagado entre a conferência e a transação recebe "não
 *   encontrado", não erro de chave estrangeira.
 * O fornecedor "da fazenda" e o "arquivado" são gravados direto nas colunas da
 * DA2 (fazenda_dona_id, arquivado_em), sem passar pelo FornecedorService.
 */
class FornecedorNasGravacoesTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAGEM_ROTA = 'Fornecedor não encontrado nesta fazenda.';

    private int $fazenda;

    private int $outraFazenda;

    private int $usuarioId;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Três Barras'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Sítio Ribeirão Fundo'])->id;
        $usuario = app(AuthService::class)->registrar('Tadeu', 'tadeu@tresbarras.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->usuarioId = $usuario->id;
        $this->token = Usuario::where('email', 'tadeu@tresbarras.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    // ---------------------------------------------------------------- criação

    private function daFazenda(int $fazendaId, string $nome): Fornecedor
    {
        return Fornecedor::forceCreate(['nome' => $nome, 'fazenda_dona_id' => $fazendaId]);
    }

    private function arquivado(int $fazendaId, string $nome): Fornecedor
    {
        return Fornecedor::forceCreate(['nome' => $nome, 'fazenda_dona_id' => $fazendaId, 'arquivado_em' => now()]);
    }

    private function ponte(int $fazendaId): Fornecedor
    {
        return Fornecedor::create(['nome' => 'Ponte '.$fazendaId, 'fazenda_id' => $fazendaId]);
    }

    private function geralAntigo(): Fornecedor
    {
        return Fornecedor::create(['nome' => 'Fornecedor Antigo do Cadastro Geral']);
    }

    /** Cria o fornecedor do tipo pedido, para ser usado pela fazenda do teste. */
    private function fornecedorDoTipo(string $tipo): int
    {
        return match ($tipo) {
            'de_outra_fazenda' => $this->daFazenda($this->outraFazenda, 'Cerealista Vale Verde')->id,
            'arquivado' => $this->arquivado($this->fazenda, 'Pecuária Santa Rita')->id,
            'generico_do_sistema' => Fornecedor::genericoDeAnimalRecebido()->id,
            'ponte_de_outra_fazenda' => $this->ponte($this->outraFazenda)->id,
            'ponte_da_propria_fazenda' => $this->ponte($this->fazenda)->id,
            'geral_antigo' => $this->geralAntigo()->id,
        };
    }

    public static function tiposRecusadosNaRota(): array
    {
        return [
            'de outra fazenda' => ['de_outra_fazenda'],
            'arquivado' => ['arquivado'],
            'generico do sistema' => ['generico_do_sistema'],
            'ponte do marketplace de outra fazenda' => ['ponte_de_outra_fazenda'],
            'ponte do marketplace da propria fazenda' => ['ponte_da_propria_fazenda'],
            'geral antigo' => ['geral_antigo'],
        ];
    }

    // ------------------------------------------------------------------ corpos

    private function corpo(string $rota, int $fornecedorId, string $chave): array
    {
        return match ($rota) {
            'compras' => [
                'fazenda_id' => $this->fazenda, 'fornecedor_id' => $fornecedorId,
                'valores_por_animal' => [4130, 5270], 'data_compra' => '2026-11-03', 'chave_idempotencia' => $chave,
            ],
            'compras-insumo' => [
                'fazenda_id' => $this->fazenda, 'fornecedor_id' => $fornecedorId,
                'itens' => [['insumo_novo' => ['nome' => 'Ureia Pecuária 50kg', 'unidade' => 'saco'], 'quantidade' => 37, 'valor_unitario' => 8.5]],
                'data_compra' => '2026-11-03', 'chave_idempotencia' => $chave,
            ],
            'arrendamentos' => [
                'fazenda_id' => $this->fazenda, 'fornecedor_id' => $fornecedorId,
                'valor_parcela' => 9650, 'periodicidade' => 'mensal',
                'data_inicio' => '2026-12-01 00:00:00', 'data_fim' => '2027-12-01 00:00:00', 'chave_idempotencia' => $chave,
            ],
        };
    }

    private function postar(string $rota, int $fornecedorId, string $chave)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/{$rota}", $this->corpo($rota, $fornecedorId, $chave));
    }

    private function assertNadaGravado(): void
    {
        $this->assertSame(0, Compra::count());
        $this->assertSame(0, CompraInsumo::count());
        $this->assertSame(0, Arrendamento::count());
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, ObrigacaoFinanceira::count());
    }

    // ------------------------------------------------------------------- rotas

    public static function rotas(): array
    {
        return ['compra' => ['compras'], 'compra de insumo' => ['compras-insumo'], 'arrendamento' => ['arrendamentos']];
    }

    #[DataProvider('rotas')]
    public function test_rota_aceita_fornecedor_da_fazenda_e_ativo(string $rota): void
    {
        $fornecedor = $this->daFazenda($this->fazenda, 'Agropecuária Boa Esperança');

        $this->postar($rota, $fornecedor->id, "ok-{$rota}")->assertStatus(201);

        $this->assertSame(1, Compra::count() + CompraInsumo::count() + Arrendamento::count());
    }

    #[DataProvider('rotas')]
    public function test_rota_com_fornecedor_inexistente_recebe_a_mensagem_de_nao_encontrado_nesta_fazenda(string $rota): void
    {
        $resposta = $this->postar($rota, 987654, "inexistente-{$rota}");

        $resposta->assertStatus(422);
        $resposta->assertExactJson(['mensagem' => self::MENSAGEM_ROTA]);
        $this->assertNadaGravado();
    }

    #[DataProvider('tiposRecusadosNaRota')]
    public function test_compra_pela_rota_recusa_o_fornecedor_que_nao_e_da_fazenda_ativo(string $tipo): void
    {
        $this->assertRotaRecusaIgualAoInexistente('compras', $tipo);
    }

    #[DataProvider('tiposRecusadosNaRota')]
    public function test_compra_de_insumo_pela_rota_recusa_o_fornecedor_que_nao_e_da_fazenda_ativo(string $tipo): void
    {
        $this->assertRotaRecusaIgualAoInexistente('compras-insumo', $tipo);
    }

    #[DataProvider('tiposRecusadosNaRota')]
    public function test_arrendamento_pela_rota_recusa_o_fornecedor_que_nao_e_da_fazenda_ativo(string $tipo): void
    {
        $this->assertRotaRecusaIgualAoInexistente('arrendamentos', $tipo);
    }

    /** A resposta não pode distinguir "existe mas não é seu" de "não existe" (INV-029). */
    private function assertRotaRecusaIgualAoInexistente(string $rota, string $tipo): void
    {
        $referencia = $this->postar($rota, 987654, "ref-{$rota}-{$tipo}");
        $fornecedorId = $this->fornecedorDoTipo($tipo);

        $resposta = $this->postar($rota, $fornecedorId, "recusa-{$rota}-{$tipo}");

        $resposta->assertStatus(422);
        $resposta->assertExactJson(['mensagem' => self::MENSAGEM_ROTA]);
        $this->assertSame($referencia->getContent(), $resposta->getContent());
        $this->assertNadaGravado();
    }

    public function test_a_resposta_da_rota_nao_revela_o_nome_do_fornecedor_de_outra_fazenda(): void
    {
        $alheio = $this->daFazenda($this->outraFazenda, 'Cerealista Vale Verde');

        $resposta = $this->postar('compras', $alheio->id, 'sigilo-1');

        $resposta->assertStatus(422);
        $resposta->assertExactJson(['mensagem' => self::MENSAGEM_ROTA]);
        $this->assertStringNotContainsString('Vale Verde', $resposta->getContent());
    }

    public function test_fornecedor_arquivado_volta_a_valer_na_rota_depois_de_reativado(): void
    {
        $fornecedor = $this->arquivado($this->fazenda, 'Pecuária Santa Rita');
        $this->postar('compras', $fornecedor->id, 'arq-1')->assertStatus(422);

        Fornecedor::where('id', $fornecedor->id)->update(['arquivado_em' => null]);

        $this->postar('compras', $fornecedor->id, 'arq-2')->assertStatus(201);
    }

    // ----------------------------------------------------------------- serviços

    private function compraService(int $fornecedorId, string $chave): array
    {
        return app(CompraService::class)->registrar($this->usuarioId, $this->fazenda, $fornecedorId, [3310, 2480], '2026-11-04', $chave);
    }

    private function insumoService(int $fornecedorId, string $chave): array
    {
        return app(CompraInsumoService::class)->registrar($this->usuarioId, $this->fazenda, $fornecedorId, [
            ['insumo_novo' => ['nome' => 'Núcleo Proteico '.$chave, 'unidade' => 'frasco'], 'quantidade' => 23, 'valor_unitario' => 14.75],
        ], '2026-11-04', $chave);
    }

    private function arrendamentoService(int $fornecedorId, string $chave): array
    {
        return app(ArrendamentoService::class)->registrar(
            $this->usuarioId, $this->fazenda, $fornecedorId, 3670.0, 'anual', '2026-12-01 00:00:00', '2028-12-01 00:00:00', $chave
        );
    }

    public static function servicos(): array
    {
        return ['compra' => ['compraService'], 'compra de insumo' => ['insumoService'], 'arrendamento' => ['arrendamentoService']];
    }

    #[DataProvider('servicos')]
    public function test_servico_aceita_o_fornecedor_da_fazenda_ativo(string $metodo): void
    {
        $fornecedor = $this->daFazenda($this->fazenda, 'Agropecuária Boa Esperança');

        $resultado = $this->$metodo($fornecedor->id, 'svc-da-fazenda');

        $this->assertFalse($resultado['reenvio_detectado']);
    }

    #[DataProvider('servicos')]
    public function test_servico_aceita_o_fornecedor_sem_dono_generico_ponte_e_geral_antigo(string $metodo): void
    {
        $this->assertFalse($this->$metodo(Fornecedor::genericoDeAnimalRecebido()->id, 'svc-generico')['reenvio_detectado']);
        $this->assertFalse($this->$metodo($this->ponte($this->outraFazenda)->id, 'svc-ponte')['reenvio_detectado']);
        $this->assertFalse($this->$metodo($this->geralAntigo()->id, 'svc-geral')['reenvio_detectado']);
    }

    #[DataProvider('servicos')]
    public function test_servico_recusa_o_fornecedor_de_outra_fazenda_sem_gravar(string $metodo): void
    {
        $alheio = $this->daFazenda($this->outraFazenda, 'Cerealista Vale Verde');

        try {
            $this->$metodo($alheio->id, 'svc-alheio');
            $this->fail('O fornecedor de outra fazenda foi aceito.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não encontrado', $e->getMessage());
        }
        $this->assertNadaGravado();
    }

    #[DataProvider('servicos')]
    public function test_servico_recusa_o_fornecedor_arquivado_sem_gravar(string $metodo): void
    {
        $arquivado = $this->arquivado($this->fazenda, 'Pecuária Santa Rita');

        try {
            $this->$metodo($arquivado->id, 'svc-arquivado');
            $this->fail('O fornecedor arquivado foi aceito.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não encontrado', $e->getMessage());
        }
        $this->assertNadaGravado();
    }

    // ---------------------------------------------- Marketplace e receber animal

    private function aprovarKyc(int $fazendaId): void
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Fazenda::where('id', $fazendaId)->update(['titular_id' => $titular->id]);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
    }

    public function test_marketplace_continua_comprando_com_a_ponte_da_fazenda_vendedora(): void
    {
        $vendedora = $this->outraFazenda;
        $compradora = $this->fazenda;
        $joaquim = Usuario::create(['nome' => 'Joaquim'])->id;
        Papel::create(['usuario_id' => $joaquim, 'fazenda_id' => $vendedora, 'papel' => 'dono']);
        $this->aprovarKyc($compradora);

        $anuncio = Anuncio::create(['fazenda_id' => $vendedora, 'preco_total' => 1870, 'status' => 'ativo', 'publicado_em' => '2026-11-01']);
        $a1 = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 1130, 'status' => 'ativo']);
        $a2 = Animal::create(['fazenda_id' => $vendedora, 'lote_id' => null, 'custo_aquisicao' => 910, 'status' => 'ativo']);
        $anuncio->animais()->attach([$a1->id, $a2->id]);

        $service = app(NegociacaoService::class);
        $negociacao = $service->propor($this->usuarioId, $anuncio->id, $compradora, 1870, 'mkt-forn-1')['negociacao'];
        $service->aceitar($joaquim, $negociacao->id);
        $service->confirmarVendedor($joaquim, $negociacao->id);
        $service->confirmarComprador($this->usuarioId, $negociacao->id);

        $compra = Compra::findOrFail($negociacao->fresh()->compra_id);
        $this->assertSame($compradora, $compra->fazenda_id);
        $this->assertSame($vendedora, $compra->fornecedor->fazenda_id);
        $this->assertSame(1, Fornecedor::where('fazenda_id', $vendedora)->count());
    }

    public function test_receber_animal_em_pagamento_continua_comprando_com_o_generico(): void
    {
        $this->aprovarKyc($this->fazenda);
        $venda = Venda::create([
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'venda-forn-1', 'animal_ids' => [],
            'data_venda' => '2026-11-01 10:00:00', 'valor_bruto' => 5120, 'cpv' => 0, 'deducao_fiscal' => 0,
            'fiscal_e_premissa' => true, 'receita_liquida' => 5120,
        ]);
        $obrigacao = ObrigacaoFinanceira::create(['fazenda_id' => $this->fazenda, 'venda_id' => $venda->id, 'direcao' => 'a_receber', 'valor' => 5120]);
        $forma = FormaPagamento::create([
            'obrigacao_financeira_id' => $obrigacao->id, 'nome' => 'parcela unica', 'unidade' => 'dinheiro',
            'valor' => 2765, 'data' => '2026-11-02', 'vencimento' => '2026-12-02',
        ]);

        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->postJson("/api/formas-pagamento/{$forma->id}/liquidar", ['meio' => 'especie'])
            ->assertOk();

        $compra = Compra::where('chave_idempotencia', "forma-pagamento-{$forma->id}:recebimento")->sole();
        $this->assertSame($this->fazenda, $compra->fazenda_id);
        $this->assertSame(Fornecedor::CHAVE_ANIMAL_RECEBIDO, $compra->fornecedor->chave_sistema);
        $this->assertEqualsWithDelta(2765.00, (float) $compra->valor_total, 0.001);
    }

    // --------------------------------------------- fornecedor apagado antes da transação

    /** Apaga o fornecedor na hora em que a primeira transação abre, depois da conferência prévia. */
    private function apagarQuandoATransacaoAbrir(int $fornecedorId): void
    {
        $armado = true;
        $this->app['events']->listen(TransactionBeginning::class, function () use (&$armado, $fornecedorId) {
            if ($armado) {
                $armado = false;
                DB::table('fornecedores')->where('id', $fornecedorId)->delete();
            }
        });
    }

    #[DataProvider('servicos')]
    public function test_fornecedor_apagado_antes_da_transacao_recebe_nao_encontrado_e_nao_erro_de_banco(string $metodo): void
    {
        $fornecedor = $this->daFazenda($this->fazenda, 'Agropecuária Boa Esperança');
        $this->apagarQuandoATransacaoAbrir($fornecedor->id);

        try {
            $this->$metodo($fornecedor->id, 'apagado-1');
            $this->fail('A gravação com fornecedor apagado foi aceita.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não encontrado', $e->getMessage());
        }
        $this->assertNadaGravado();
    }
}
