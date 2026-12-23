<?php

namespace Tests\Feature\VerticalPatrimonioInicial;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\Conta;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\Lancamento;
use App\Models\LancamentoFiscal;
use App\Models\ObrigacaoFinanceira;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\CompraService;
use App\Services\OutboxService;
use App\Services\PatrimonioInicialService;
use App\Services\VendaService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 2, DA8: o rebanho existente é um fato próprio, sem dinheiro. Os
 * valores dos grupos são todos diferentes entre si, para um valor trocado
 * de lugar aparecer.
 */
class PatrimonioInicialDominioTest extends TestCase
{
    use RefreshDatabase;

    private PatrimonioInicialService $servico;

    private int $titular;

    private int $fazenda;

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        // As vendas daqui têm data fixa: o hoje do teste é o da mais nova (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-10 15:00:00', 'UTC'));
        $this->servico = app(PatrimonioInicialService::class);
        $this->titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj'])->id;
        $this->fazenda = Fazenda::create(['nome' => 'Sítio Boa Esperança', 'titular_id' => $this->titular])->id;
        $this->usuario = Usuario::create(['nome' => 'Helena'])->id;
        Papel::create(['usuario_id' => $this->usuario, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
    }

    /** @return array<int,array<string,mixed>> */
    private function doisGrupos(): array
    {
        return [
            ['quantidade' => 7, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4800.00'],
            ['quantidade' => 3, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Angus', 'valor_por_cabeca' => '2350.50'],
        ];
    }

    private function registrar(array $grupos, string $chave = 'rebanho-1', string $data = '2026-12-01'): array
    {
        return $this->servico->registrar($this->usuario, $this->fazenda, $grupos, $data, $chave);
    }

    private function recusa(array $grupos, string $trecho = ''): void
    {
        try {
            $this->registrar($grupos, 'recusada');
            $this->fail('Era para recusar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
        $this->assertSame(0, Animal::count(), 'recusa nao grava animal');
        $this->assertSame(0, DB::table('entradas_patrimonio_inicial')->count(), 'recusa nao grava entrada');
        $this->assertSame(0, EventoDominio::count(), 'recusa nao grava evento');
    }

    public function test_dois_grupos_viram_animais_com_o_que_foi_declarado(): void
    {
        $r = $this->registrar($this->doisGrupos());

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame(10, $r['entrada']->quantidade);
        $this->assertSame('40651.50', (string) $r['entrada']->valor_total_declarado); // 7 x 4800,00 + 3 x 2350,50
        $this->assertSame('2026-12-01', $r['entrada']->data_referencia->toDateString());
        $this->assertCount(10, $r['animais']);

        $femeas = Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'femea')->get();
        $machos = Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'macho')->get();
        $this->assertCount(7, $femeas);
        $this->assertCount(3, $machos);
        foreach ($femeas as $a) {
            $this->assertSame('adulto', $a->categoria);
            $this->assertSame('Nelore', $a->raca);
            $this->assertSame('4800.00', (string) $a->custo_aquisicao);
        }
        foreach ($machos as $a) {
            $this->assertSame('jovem', $a->categoria);
            $this->assertSame('Angus', $a->raca);
            $this->assertSame('2350.50', (string) $a->custo_aquisicao);
        }
        foreach (Animal::all() as $a) {
            $this->assertSame('patrimonio_inicial', $a->tipo_origem);
            $this->assertSame('ativo', $a->status);
            $this->assertNull($a->lote_id);
        }

        $itens = DB::table('entrada_patrimonio_inicial_animais')->where('entrada_id', $r['entrada']->id)->get();
        $this->assertCount(10, $itens);
        $this->assertSame(7, $itens->where('sexo_declarado', 'femea')->where('valor_declarado', '4800.00')->count());
        $this->assertSame(3, $itens->where('categoria_declarada', 'jovem')->where('raca_declarada', 'Angus')->where('valor_declarado', '2350.50')->count());
    }

    public function test_raca_e_opcional_e_normalizada(): void
    {
        $this->registrar([
            ['quantidade' => 2, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => '  Nelore   Pintado ', 'valor_por_cabeca' => '1650.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '3999.99'],
        ]);

        $this->assertSame(2, Animal::where('raca', 'Nelore Pintado')->where('sexo', 'a_sexar')->count());
        $this->assertSame(1, Animal::whereNull('raca')->where('sexo', 'femea')->count());
    }

    public function test_valor_por_cabeca_e_obrigatorio_e_maior_que_zero(): void
    {
        $base = ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto'];

        $this->recusa([$base]);
        $this->recusa([$base + ['valor_por_cabeca' => '0.00']]);
        $this->recusa([$base + ['valor_por_cabeca' => '-10.00']]);
        $this->recusa([$base + ['valor_por_cabeca' => '']]);
    }

    public function test_o_valor_total_do_grupo_nao_vale_no_rebanho_existente(): void
    {
        $this->recusa([['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_total' => '9000.00']]);
    }

    public function test_reprodutor_so_macho(): void
    {
        $this->recusa([
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'valor_por_cabeca' => '4100.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'reprodutor', 'valor_por_cabeca' => '9000.00'],
        ], 'Grupo 2');
        $this->recusa([['quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'reprodutor', 'valor_por_cabeca' => '9000.00']], 'Grupo 1');

        $r = $this->registrar([['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Brahman', 'valor_por_cabeca' => '18500.00']], 'touros');
        $this->assertSame(2, Animal::where('categoria', 'reprodutor')->where('sexo', 'macho')->count());
        $this->assertSame('37000.00', (string) $r['entrada']->valor_total_declarado);
    }

    public function test_sexo_categoria_e_quantidade_invalidos_sao_recusados(): void
    {
        $this->recusa([['quantidade' => 1, 'sexo' => 'indefinido', 'categoria' => 'adulto', 'valor_por_cabeca' => '1000.00']]);
        $this->recusa([['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'velha', 'valor_por_cabeca' => '1000.00']]);
        $this->recusa([['quantidade' => 1, 'sexo' => 'femea', 'valor_por_cabeca' => '1000.00']]);
        $this->recusa([['quantidade' => 0, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '1000.00']]);
        $this->recusa([]);
    }

    public function test_limite_de_mil_animais_por_registro_somando_os_grupos(): void
    {
        $this->recusa([
            ['quantidade' => 600, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '3100.00'],
            ['quantidade' => 401, 'sexo' => 'macho', 'categoria' => 'adulto', 'valor_por_cabeca' => '3300.00'],
        ], '1.000');

        $r = $this->registrar([
            ['quantidade' => 600, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '3100.00'],
            ['quantidade' => 400, 'sexo' => 'macho', 'categoria' => 'adulto', 'valor_por_cabeca' => '3300.00'],
        ], 'mil');
        $this->assertSame(1000, $r['entrada']->quantidade);
        $this->assertSame(1000, Animal::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame('3180000.00', (string) $r['entrada']->valor_total_declarado);
    }

    public function test_nao_cria_obrigacao_parcela_lancamento_fiscal_compra_nem_fornecedor(): void
    {
        $this->registrar($this->doisGrupos());

        $this->assertSame(0, ObrigacaoFinanceira::count());
        $this->assertSame(0, FormaPagamento::count());
        $this->assertSame(0, LancamentoFiscal::count());
        $this->assertSame(0, Compra::count());
        $this->assertSame(0, DB::table('compra_itens')->count());
        $this->assertSame(0, Fornecedor::count());
        $this->assertSame(0, Lancamento::count());
        $this->assertSame(0, Conta::count());
    }

    public function test_a_carteira_nao_muda_depois_de_processar_os_eventos(): void
    {
        $fornecedor = Fornecedor::create(['nome' => 'Marília'])->id;
        app(CompraService::class)->registrar($this->usuario, $this->fazenda, $fornecedor, [3000.00], '2026-11-01', 'compra-antes');
        app(OutboxService::class)->processarPendentes();
        $antes = [Conta::count(), Lancamento::count(), Conta::where('tipo', 'bovino')->first()->fresh()->saldo, Fornecedor::count()];
        $this->assertSame(1, $antes[1]);

        $this->registrar($this->doisGrupos());
        app(OutboxService::class)->processarPendentes();

        $this->assertSame($antes[0], Conta::count());
        $this->assertSame($antes[1], Lancamento::count());
        $this->assertEquals($antes[2], Conta::where('tipo', 'bovino')->first()->fresh()->saldo);
        $this->assertSame($antes[3], Fornecedor::count());
        $this->assertSame(1, EventoDominio::where('tipo', 'patrimonio_inicial_registrado')->count());
    }

    public function test_grava_o_evento_patrimonio_inicial_registrado(): void
    {
        $r = $this->registrar($this->doisGrupos());

        $eventos = EventoDominio::where('tipo', 'patrimonio_inicial_registrado')->get();
        $this->assertCount(1, $eventos);
        $this->assertSame($this->fazenda, $eventos[0]->fazenda_id);
        $this->assertSame('rebanho-1:evento', $eventos[0]->chave_idempotencia);
        $this->assertSame($r['entrada']->id, $eventos[0]->payload['entrada_id']);
    }

    public function test_reenvio_com_a_mesma_chave_nao_duplica_nada(): void
    {
        $primeiro = $this->registrar($this->doisGrupos());
        $segundo = $this->registrar($this->doisGrupos());

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['entrada']->id, $segundo['entrada']->id);
        $this->assertSame(10, Animal::count());
        $this->assertSame(1, DB::table('entradas_patrimonio_inicial')->count());
        $this->assertSame(10, DB::table('entrada_patrimonio_inicial_animais')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'patrimonio_inicial_registrado')->count());
    }

    public function test_chave_vazia_e_recusada(): void
    {
        $this->expectException(DomainException::class);
        $this->registrar($this->doisGrupos(), '  ');
    }

    public function test_usuario_sem_relacao_com_a_fazenda_e_recusado_sem_efeito(): void
    {
        $intruso = Usuario::create(['nome' => 'Intruso'])->id;

        try {
            $this->servico->registrar($intruso, $this->fazenda, $this->doisGrupos(), '2026-12-01', 'ataque');
            $this->fail('Era para recusar.');
        } catch (DomainException) {
            // esperado
        }
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, DB::table('entradas_patrimonio_inicial')->count());
    }

    public function test_outra_fazenda_tem_o_seu_rebanho_e_a_mesma_chave_vale_em_cada_uma(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Fazenda Serra Azul'])->id;
        $outroUsuario = Usuario::create(['nome' => 'Beto'])->id;
        Papel::create(['usuario_id' => $outroUsuario, 'fazenda_id' => $outraFazenda, 'papel' => 'dono']);

        $this->registrar($this->doisGrupos(), 'mesma-chave');
        $b = $this->servico->registrar($outroUsuario, $outraFazenda, [
            ['quantidade' => 4, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'valor_por_cabeca' => '3725.00'],
        ], '2026-12-02', 'mesma-chave');

        $this->assertFalse($b['reenvio_detectado']);
        $this->assertSame(4, Animal::where('fazenda_id', $outraFazenda)->count());
        $this->assertSame(10, Animal::where('fazenda_id', $this->fazenda)->count());
        $this->assertSame('14900.00', (string) $b['entrada']->valor_total_declarado);
        // o dono de uma não registra na outra
        $this->assertThrows(
            fn () => $this->servico->registrar($outroUsuario, $this->fazenda, $this->doisGrupos(), '2026-12-02', 'invasao'),
            DomainException::class
        );
    }

    public function test_a_venda_de_uma_vaca_do_rebanho_existente_tem_cpv_igual_ao_valor_declarado(): void
    {
        $this->registrar($this->doisGrupos());
        $vaca = Animal::where('fazenda_id', $this->fazenda)->where('sexo', 'femea')->firstOrFail();

        $venda = app(VendaService::class)->registrar($this->usuario, $this->fazenda, [$vaca->id], 5300.00, '2026-12-10 10:00:00', 'venda-vaca')['venda'];

        $this->assertSame('4800.00', (string) Venda::find($venda->id)->cpv);
        $this->assertSame('vendido', $vaca->fresh()->status);
    }
}
