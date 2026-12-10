<?php

namespace Tests\Feature\VerticalFornecedor;

use App\Models\Arrendamento;
use App\Models\Compra;
use App\Models\CompraInsumo;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\FornecedorService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fornecedor da fazenda (DA2 e DA4 do PLAN.md da etapa 2, E1): cada fazenda
 * cadastra, edita, arquiva, reativa e exclui os seus. Assinaturas esperadas
 * do FornecedorService (a T04 as cria):
 *
 *   cadastrar(int $usuarioId, int $fazendaId, string $nome, ?string $telefone, ?string $documento, string $chave): array{reenvio_detectado, fornecedor}
 *   editar(int $usuarioId, int $fazendaId, int $fornecedorId, string $nome, ?string $telefone, ?string $documento, string $chave): Fornecedor
 *   arquivar|reativar(int $usuarioId, int $fazendaId, int $fornecedorId, string $chave): Fornecedor
 *   excluir(int $usuarioId, int $fazendaId, int $fornecedorId, string $chave): void
 */
class FornecedorDominioTest extends TestCase
{
    use RefreshDatabase;

    private FornecedorService $fornecedores;

    private int $fazenda;

    private int $outraFazenda;

    private int $jose;

    private int $mariazinha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fornecedores = app(FornecedorService::class);

        $this->fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Chácara da Mariazinha'])->id;
        $this->jose = Usuario::create(['nome' => 'José'])->id;
        $this->mariazinha = Usuario::create(['nome' => 'Mariazinha'])->id;
        Papel::create(['usuario_id' => $this->jose, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->mariazinha, 'fazenda_id' => $this->outraFazenda, 'papel' => 'dono']);
    }

    private function cadastrar(string $chave, string $nome = 'Agropecuária Boa Vista', ?string $telefone = null, ?string $documento = null): Fornecedor
    {
        return $this->fornecedores->cadastrar($this->jose, $this->fazenda, $nome, $telefone, $documento, $chave)['fornecedor'];
    }

    private function eventos(string $tipo): int
    {
        return EventoDominio::where('tipo', $tipo)->where('fazenda_id', $this->fazenda)->count();
    }

    private function totalDeEventos(): int
    {
        return EventoDominio::where('fazenda_id', $this->fazenda)->count();
    }

    private function recusa(callable $acao, string $trecho): void
    {
        try {
            $acao();
            $this->fail('esperava DomainException, nenhuma foi lançada.');
        } catch (DomainException $e) {
            $this->assertStringContainsStringIgnoringCase($trecho, $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- cadastrar

    public function test_cadastrar_guarda_nome_aparado_telefone_e_documento_so_com_digitos_na_fazenda_dona(): void
    {
        $resultado = $this->fornecedores->cadastrar(
            $this->jose, $this->fazenda, '  Agropecuária Boa Vista  ', '(65) 99999-1234', '11.222.333/0001-81', 'forn-1'
        );

        $this->assertFalse($resultado['reenvio_detectado']);
        $fornecedor = $resultado['fornecedor']->fresh();
        $this->assertSame('Agropecuária Boa Vista', $fornecedor->nome);
        $this->assertSame('(65) 99999-1234', $fornecedor->telefone);
        $this->assertSame('11222333000181', $fornecedor->documento);
        $this->assertSame($this->fazenda, (int) $fornecedor->fazenda_dona_id);
        $this->assertNull($fornecedor->arquivado_em);
        $this->assertNull($fornecedor->fazenda_id, 'nao_e_ponte_do_marketplace');
        $this->assertNull($fornecedor->chave_sistema, 'nao_e_do_sistema');
        $this->assertSame('forn-1', $fornecedor->chave_idempotencia);
        $this->assertSame(1, $this->eventos('fornecedor_cadastrado'));
        $this->assertTrue(EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'forn-1:evento')->exists());
    }

    public function test_cadastrar_so_com_nome_deixa_telefone_e_documento_nulos(): void
    {
        $fornecedor = $this->cadastrar('forn-2', 'Sal e Cia')->fresh();

        $this->assertSame('Sal e Cia', $fornecedor->nome);
        $this->assertNull($fornecedor->telefone);
        $this->assertNull($fornecedor->documento);
    }

    public function test_cadastrar_aceita_cpf_valido_so_com_digitos(): void
    {
        $fornecedor = $this->cadastrar('forn-3', 'Seu Almeida', null, '52998224725')->fresh();

        $this->assertSame('52998224725', $fornecedor->documento);
    }

    public function test_nome_e_obrigatorio_aparado_e_vai_ate_120(): void
    {
        $this->recusa(fn () => $this->cadastrar('forn-4', ''), 'nome');
        $this->recusa(fn () => $this->cadastrar('forn-5', "   \t "), 'nome');
        $this->recusa(fn () => $this->cadastrar('forn-6', str_repeat('A', 121)), 'nome');
        $this->assertSame(0, Fornecedor::count());
        $this->assertSame(0, $this->totalDeEventos());

        $limite = $this->cadastrar('forn-7', str_repeat('B', 120));
        $this->assertSame(120, mb_strlen($limite->fresh()->nome));
    }

    public function test_telefone_vai_ate_30_caracteres(): void
    {
        $this->recusa(fn () => $this->cadastrar('forn-8', 'Rancho Seco', str_repeat('9', 31)), 'telefone');
        $this->assertSame(0, Fornecedor::count());

        $limite = $this->cadastrar('forn-9', 'Rancho Seco', str_repeat('9', 30));
        $this->assertSame(str_repeat('9', 30), $limite->fresh()->telefone);
    }

    /** @return array<string, array{string}> */
    public static function documentosInvalidos(): array
    {
        return [
            'cpf com digito verificador errado' => ['529.982.247-24'],
            'cnpj com digito verificador errado' => ['11.222.333/0001-82'],
            'cpf todo igual' => ['111.111.111-11'],
            'dez digitos' => ['1234567890'],
            'doze digitos' => ['123456789012'],
            'treze digitos' => ['1122233300018'],
            'com letras' => ['ABC.DEF.GHI-JK'],
        ];
    }

    #[DataProvider('documentosInvalidos')]
    public function test_documento_invalido_e_recusado_sem_efeito(string $documento): void
    {
        $this->recusa(fn () => $this->cadastrar('forn-doc', 'Fazenda Vizinha', null, $documento), 'documento');

        $this->assertSame(0, Fornecedor::count());
        $this->assertSame(0, $this->totalDeEventos());
    }

    public function test_chave_de_idempotencia_vazia_e_recusada(): void
    {
        $this->recusa(fn () => $this->cadastrar(''), 'chave');
        $this->assertSame(0, Fornecedor::count());
    }

    public function test_reenvio_do_cadastro_devolve_o_mesmo_fornecedor_sem_efeito_novo(): void
    {
        $primeiro = $this->fornecedores->cadastrar($this->jose, $this->fazenda, 'Agropecuária Boa Vista', '65988887777', null, 'forn-reenvio');
        $reenvio = $this->fornecedores->cadastrar($this->jose, $this->fazenda, 'Agropecuária Boa Vista', '65988887777', null, 'forn-reenvio');

        $this->assertFalse($primeiro['reenvio_detectado']);
        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeiro['fornecedor']->id, $reenvio['fornecedor']->id);
        $this->assertSame(1, Fornecedor::where('fazenda_dona_id', $this->fazenda)->count());
        $this->assertSame(1, $this->eventos('fornecedor_cadastrado'));
    }

    public function test_usuario_sem_relacao_com_a_fazenda_nao_cadastra(): void
    {
        $this->recusa(
            fn () => $this->fornecedores->cadastrar($this->jose, $this->outraFazenda, 'Intruso Ltda', null, null, 'forn-intruso'),
            'Fazenda não encontrada'
        );

        $this->assertSame(0, Fornecedor::count());
        $this->assertSame(0, EventoDominio::where('fazenda_id', $this->outraFazenda)->count());
    }

    // ------------------------------------------------------------------- editar

    public function test_editar_muda_os_campos_e_grava_antes_e_depois_no_evento(): void
    {
        $fornecedor = $this->cadastrar('forn-10', 'Casa do Gado', '65911112222', '52998224725');

        $editado = $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, '  Casa do Gado e Sal ', '65933334444', '11.444.777/0001-61', 'edit-1');

        $this->assertSame('Casa do Gado e Sal', $editado->nome);
        $banco = $fornecedor->fresh();
        $this->assertSame('Casa do Gado e Sal', $banco->nome);
        $this->assertSame('65933334444', $banco->telefone);
        $this->assertSame('11444777000161', $banco->documento);
        $this->assertSame($this->fazenda, (int) $banco->fazenda_dona_id);

        $evento = EventoDominio::where('tipo', 'fornecedor_editado')->where('fazenda_id', $this->fazenda)->sole();
        $this->assertSame('edit-1:evento', $evento->chave_idempotencia);
        $this->assertSame('Casa do Gado', $evento->payload['antes']['nome']);
        $this->assertSame('65911112222', $evento->payload['antes']['telefone']);
        $this->assertSame('52998224725', $evento->payload['antes']['documento']);
        $this->assertSame('Casa do Gado e Sal', $evento->payload['depois']['nome']);
        $this->assertSame('65933334444', $evento->payload['depois']['telefone']);
        $this->assertSame('11444777000161', $evento->payload['depois']['documento']);
    }

    public function test_editar_pode_limpar_telefone_e_documento(): void
    {
        $fornecedor = $this->cadastrar('forn-11', 'Estância Rio Claro', '65922223333', '52998224725');

        $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Estância Rio Claro', null, null, 'edit-2');

        $banco = $fornecedor->fresh();
        $this->assertNull($banco->telefone);
        $this->assertNull($banco->documento);
    }

    public function test_editar_aplica_as_mesmas_regras_de_nome_e_documento(): void
    {
        $fornecedor = $this->cadastrar('forn-12', 'Pasto Verde', '65944445555', '52998224725');

        $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, '  ', null, null, 'edit-3'), 'nome');
        $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Pasto Verde', null, '529.982.247-24', 'edit-4'), 'documento');

        $banco = $fornecedor->fresh();
        $this->assertSame('Pasto Verde', $banco->nome);
        $this->assertSame('52998224725', $banco->documento);
        $this->assertSame(0, $this->eventos('fornecedor_editado'));
    }

    public function test_editar_fornecedor_arquivado_e_recusado_sem_efeito(): void
    {
        $fornecedor = $this->cadastrar('forn-13', 'Fazenda Antiga');
        $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-13');

        $this->recusa(fn () => $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Outro Nome', null, null, 'edit-5'), 'arquivado');

        $this->assertSame('Fazenda Antiga', $fornecedor->fresh()->nome);
        $this->assertSame(0, $this->eventos('fornecedor_editado'));
    }

    public function test_reenvio_da_edicao_nao_aplica_de_novo_nem_grava_evento_novo(): void
    {
        $fornecedor = $this->cadastrar('forn-14', 'Curral Novo');
        $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Curral Novo II', '65955556666', null, 'edit-6');

        // Mesma chave, valores diferentes: o evento da chave já existe, devolve o estado atual.
        $reenvio = $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Outro Valor Qualquer', '65900001111', null, 'edit-6');

        $this->assertSame('Curral Novo II', $reenvio->nome);
        $this->assertSame('Curral Novo II', $fornecedor->fresh()->nome);
        $this->assertSame('65955556666', $fornecedor->fresh()->telefone);
        $this->assertSame(1, $this->eventos('fornecedor_editado'));
    }

    // ----------------------------------------------------------------- arquivar

    public function test_arquivar_fornecedor_com_compra_guarda_a_data_e_mantem_a_compra_com_o_nome(): void
    {
        $fornecedor = $this->cadastrar('forn-15', 'Fazenda Marília');
        $compra = app(CompraService::class)->registrar($this->jose, $this->fazenda, $fornecedor->id, [3100.00, 2850.00], '2026-11-10', 'compra-15')['compra'];

        $arquivado = $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-15');

        $this->assertNotNull($arquivado->arquivado_em);
        $this->assertNotNull($fornecedor->fresh()->arquivado_em);
        $this->assertSame($fornecedor->id, $compra->fresh()->fornecedor_id, 'a_compra_continua_com_o_fornecedor');
        $this->assertSame('Fazenda Marília', Compra::with('fornecedor')->find($compra->id)->fornecedor->nome);
        $this->assertSame(1, $this->eventos('fornecedor_arquivado'));
        $this->assertTrue(EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'arq-15:evento')->exists());
    }

    public function test_arquivar_so_o_ativo(): void
    {
        $fornecedor = $this->cadastrar('forn-16', 'Sítio Dois Irmãos');
        $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-16');

        $this->recusa(fn () => $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-16b'), 'arquivado');

        $this->assertSame(1, $this->eventos('fornecedor_arquivado'));
    }

    public function test_reenvio_do_arquivar_com_a_mesma_chave_devolve_o_estado_sem_erro_nem_evento_novo(): void
    {
        $fornecedor = $this->cadastrar('forn-17', 'Fazenda Três Marias');
        $primeiro = $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-17');
        $momento = $fornecedor->fresh()->arquivado_em;

        $reenvio = $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-17');

        $this->assertNotNull($reenvio->arquivado_em);
        $this->assertEquals($momento, $fornecedor->fresh()->arquivado_em);
        $this->assertSame($primeiro->id, $reenvio->id);
        $this->assertSame(1, $this->eventos('fornecedor_arquivado'));
    }

    // ----------------------------------------------------------------- reativar

    public function test_reativar_desfaz_o_arquivar_e_o_fornecedor_volta_a_ser_editavel(): void
    {
        $fornecedor = $this->cadastrar('forn-18', 'Boiadeiro Silva', '65966667777');
        $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-18');

        $reativado = $this->fornecedores->reativar($this->jose, $this->fazenda, $fornecedor->id, 'rea-18');

        $this->assertNull($reativado->arquivado_em);
        $banco = $fornecedor->fresh();
        $this->assertNull($banco->arquivado_em);
        $this->assertSame('Boiadeiro Silva', $banco->nome, 'reativar_nao_apaga_dados');
        $this->assertSame('65966667777', $banco->telefone, 'reativar_nao_apaga_dados');
        $this->assertSame(1, $this->eventos('fornecedor_reativado'));
        $this->assertTrue(EventoDominio::where('fazenda_id', $this->fazenda)->where('chave_idempotencia', 'rea-18:evento')->exists());

        $editado = $this->fornecedores->editar($this->jose, $this->fazenda, $fornecedor->id, 'Boiadeiro Silva Jr', null, null, 'edit-18');
        $this->assertSame('Boiadeiro Silva Jr', $editado->nome);
    }

    public function test_reativar_so_o_arquivado(): void
    {
        $fornecedor = $this->cadastrar('forn-19', 'Leilão do Vale');

        $this->recusa(fn () => $this->fornecedores->reativar($this->jose, $this->fazenda, $fornecedor->id, 'rea-19'), 'arquivado');

        $this->assertSame(0, $this->eventos('fornecedor_reativado'));
    }

    public function test_reenvio_do_reativar_com_a_mesma_chave_nao_faz_nada_de_novo(): void
    {
        $fornecedor = $this->cadastrar('forn-20', 'Estância Boa Esperança');
        $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-20');
        $this->fornecedores->reativar($this->jose, $this->fazenda, $fornecedor->id, 'rea-20');

        $reenvio = $this->fornecedores->reativar($this->jose, $this->fazenda, $fornecedor->id, 'rea-20');

        $this->assertNull($reenvio->arquivado_em);
        $this->assertSame(1, $this->eventos('fornecedor_reativado'));
    }

    // ------------------------------------------------------------------ excluir

    public function test_excluir_fornecedor_sem_nada_apaga_e_grava_o_evento_com_o_nome(): void
    {
        $fornecedor = $this->cadastrar('forn-21', 'Cadastro por Engano');

        $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-21');

        $this->assertNull(Fornecedor::find($fornecedor->id));
        $evento = EventoDominio::where('tipo', 'fornecedor_excluido')->where('fazenda_id', $this->fazenda)->sole();
        $this->assertSame('exc-21:evento', $evento->chave_idempotencia);
        $this->assertSame('Cadastro por Engano', $evento->payload['nome']);
    }

    public function test_excluir_fornecedor_arquivado_sem_nada_tambem_apaga(): void
    {
        $fornecedor = $this->cadastrar('forn-22', 'Arquivado Sem Uso');
        $this->fornecedores->arquivar($this->jose, $this->fazenda, $fornecedor->id, 'arq-22');

        $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-22');

        $this->assertNull(Fornecedor::find($fornecedor->id));
    }

    public function test_reenvio_do_excluir_com_a_mesma_chave_nao_faz_nada_de_novo_nem_da_erro(): void
    {
        $fornecedor = $this->cadastrar('forn-23', 'Duplicado Sem Querer');
        $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-23');

        $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-23');

        $this->assertSame(1, $this->eventos('fornecedor_excluido'));
        $this->assertNull(Fornecedor::find($fornecedor->id));
    }

    public function test_excluir_com_compra_e_recusado_e_manda_arquivar_sem_nenhum_efeito(): void
    {
        $fornecedor = $this->cadastrar('forn-24', 'Fazenda Primavera');
        app(CompraService::class)->registrar($this->jose, $this->fazenda, $fornecedor->id, [4100.00], '2026-11-02', 'compra-24a');
        app(CompraService::class)->registrar($this->jose, $this->fazenda, $fornecedor->id, [3900.00, 4300.00], '2026-11-03', 'compra-24b');
        $antes = $this->totalDeEventos();

        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-24'), 'arquive em vez de excluir');

        $this->assertNotNull(Fornecedor::find($fornecedor->id));
        $this->assertSame(2, Compra::where('fornecedor_id', $fornecedor->id)->count());
        $this->assertSame($antes, $this->totalDeEventos());
        $this->assertSame(0, $this->eventos('fornecedor_excluido'));
    }

    public function test_excluir_com_compra_de_insumo_e_recusado_sem_efeito(): void
    {
        $fornecedor = $this->cadastrar('forn-25', 'Casa do Sal');
        app(CompraInsumoService::class)->registrar(
            $this->jose, $this->fazenda, $fornecedor->id,
            [['insumo_novo' => ['nome' => 'Sal Mineral 30kg', 'unidade' => 'saco'], 'quantidade' => 7, 'valor_unitario' => 89.90]],
            '2026-11-04', 'insumo-25'
        );
        $antes = $this->totalDeEventos();

        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-25'), 'arquive em vez de excluir');

        $this->assertNotNull(Fornecedor::find($fornecedor->id));
        $this->assertSame(1, CompraInsumo::where('fornecedor_id', $fornecedor->id)->count());
        $this->assertSame($antes, $this->totalDeEventos());
    }

    public function test_excluir_com_arrendamento_e_recusado_sem_efeito(): void
    {
        $fornecedor = $this->cadastrar('forn-26', 'Terras do Norte');
        app(ArrendamentoService::class)->registrar(
            $this->jose, $this->fazenda, $fornecedor->id, 36000.00, 'anual',
            '2026-11-05 08:00:00', '2028-11-05 08:00:00', 'arrend-26'
        );
        $antes = $this->totalDeEventos();

        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-26'), 'arquive em vez de excluir');

        $this->assertNotNull(Fornecedor::find($fornecedor->id));
        $this->assertSame(1, Arrendamento::where('fornecedor_id', $fornecedor->id)->count());
        $this->assertSame($antes, $this->totalDeEventos());
    }

    public function test_a_recusa_de_excluir_diz_quantas_compras_o_fornecedor_tem(): void
    {
        $fornecedor = $this->cadastrar('forn-27', 'Fazenda Três Compras');
        $compras = app(CompraService::class);
        $compras->registrar($this->jose, $this->fazenda, $fornecedor->id, [1000.00], '2026-11-06', 'compra-27a');
        $compras->registrar($this->jose, $this->fazenda, $fornecedor->id, [2000.00], '2026-11-07', 'compra-27b');
        app(CompraInsumoService::class)->registrar(
            $this->jose, $this->fazenda, $fornecedor->id,
            [['insumo_novo' => ['nome' => 'Ivermectina 500ml', 'unidade' => 'frasco'], 'quantidade' => 4, 'valor_unitario' => 132.50]],
            '2026-11-08', 'insumo-27'
        );

        $this->recusa(fn () => $this->fornecedores->excluir($this->jose, $this->fazenda, $fornecedor->id, 'exc-27'), 'tem 3 compras');
    }
}
