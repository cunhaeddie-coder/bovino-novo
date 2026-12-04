<?php

namespace Tests\Feature\VerticalFornecedor;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ArrendamentoService;
use App\Services\AuthService;
use App\Services\CompraInsumoService;
use App\Services\CompraService;
use App\Services\FornecedorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contrato HTTP do fornecedor da fazenda (DA4 do PLAN.md da etapa 2). As
 * rotas e a forma do JSON são as do plano; a T05 as liga.
 */
class FornecedorHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuario = $usuario->id;
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = $usuario->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function cadastrarPeloServico(string $chave, string $nome, ?string $telefone = null, ?string $documento = null): Fornecedor
    {
        return app(FornecedorService::class)->cadastrar($this->usuario, $this->fazenda, $nome, $telefone, $documento, $chave)['fornecedor'];
    }

    private function eventos(string $tipo): int
    {
        return EventoDominio::where('tipo', $tipo)->where('fazenda_id', $this->fazenda)->count();
    }

    // ---------------------------------------------------------------- cadastrar

    public function test_cadastrar_devolve_201_com_o_fornecedor_no_formato_da_lista(): void
    {
        $resposta = $this->auth()->postJson('/api/fornecedores', [
            'fazenda_id' => $this->fazenda,
            'nome' => 'Agropecuária Boa Vista',
            'telefone' => '65999991234',
            'documento' => '11.222.333/0001-81',
            'chave_idempotencia' => 'http-forn-1',
        ]);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('fornecedor.nome', 'Agropecuária Boa Vista');
        $resposta->assertJsonPath('fornecedor.telefone', '65999991234');
        $resposta->assertJsonPath('fornecedor.documento', '11222333000181');
        $resposta->assertJsonPath('fornecedor.arquivado_em', null);
        $resposta->assertJsonPath('fornecedor.quantidade_compras', 0);
        $resposta->assertJsonPath('fornecedor.pode_excluir', true);
        $this->assertIsInt($resposta->json('fornecedor.id'));
        $this->assertSame($this->fazenda, (int) Fornecedor::findOrFail($resposta->json('fornecedor.id'))->fazenda_dona_id);
        $this->assertSame(1, $this->eventos('fornecedor_cadastrado'));
    }

    public function test_cadastrar_so_com_nome_aceita_telefone_e_documento_nulos(): void
    {
        $resposta = $this->auth()->postJson('/api/fornecedores', [
            'fazenda_id' => $this->fazenda,
            'nome' => 'Sal e Cia',
            'telefone' => null,
            'documento' => null,
            'chave_idempotencia' => 'http-forn-2',
        ]);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('fornecedor.telefone', null);
        $resposta->assertJsonPath('fornecedor.documento', null);
    }

    public function test_reenvio_do_cadastro_devolve_200_e_o_mesmo_fornecedor(): void
    {
        $corpo = [
            'fazenda_id' => $this->fazenda,
            'nome' => 'Curral Novo',
            'telefone' => '65988880000',
            'documento' => null,
            'chave_idempotencia' => 'http-forn-3',
        ];
        $primeira = $this->auth()->postJson('/api/fornecedores', $corpo);
        $segunda = $this->auth()->postJson('/api/fornecedores', $corpo);

        $primeira->assertStatus(201);
        $segunda->assertStatus(200);
        $segunda->assertJsonPath('reenvio_detectado', true);
        $segunda->assertJsonPath('fornecedor.id', $primeira->json('fornecedor.id'));
        $this->assertSame(1, Fornecedor::where('fazenda_dona_id', $this->fazenda)->count());
        $this->assertSame(1, $this->eventos('fornecedor_cadastrado'));
    }

    public function test_cadastrar_recusa_nome_vazio_documento_invalido_e_corpo_incompleto_sem_efeito(): void
    {
        $base = ['fazenda_id' => $this->fazenda, 'nome' => 'Rancho Seco', 'chave_idempotencia' => 'http-forn-4'];

        $this->auth()->postJson('/api/fornecedores', array_merge($base, ['nome' => '   ']))->assertStatus(422);
        $this->auth()->postJson('/api/fornecedores', array_merge($base, ['documento' => '529.982.247-24']))->assertStatus(422);
        $this->auth()->postJson('/api/fornecedores', array_merge($base, ['documento' => '11.222.333/0001-82']))->assertStatus(422);
        $this->auth()->postJson('/api/fornecedores', array_diff_key($base, ['chave_idempotencia' => 1]))->assertStatus(422);
        $this->auth()->postJson('/api/fornecedores', array_diff_key($base, ['fazenda_id' => 1]))->assertStatus(422);

        $this->assertSame(0, Fornecedor::count());
        $this->assertSame(0, $this->eventos('fornecedor_cadastrado'));
    }

    public function test_rotas_do_fornecedor_sem_token_retornam_401(): void
    {
        $this->getJson("/api/fornecedores?fazenda_id={$this->fazenda}")->assertStatus(401);
        $this->postJson('/api/fornecedores', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->putJson('/api/fornecedores/1', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/fornecedores/1/arquivar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/fornecedores/1/reativar', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/fornecedores/1/excluir', ['fazenda_id' => $this->fazenda])->assertStatus(401);
    }

    // -------------------------------------------------------------------- lista

    public function test_lista_exige_a_fazenda(): void
    {
        $this->auth()->getJson('/api/fornecedores')->assertStatus(422);
    }

    public function test_lista_traz_so_os_da_fazenda_ativos_em_ordem_de_nome_sem_o_generico_a_ponte_e_o_geral_antigo(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Chácara da Mariazinha'])->id;
        $mariazinha = Usuario::create(['nome' => 'Mariazinha'])->id;
        Papel::create(['usuario_id' => $mariazinha, 'fazenda_id' => $outraFazenda, 'papel' => 'dono']);

        $zebu = $this->cadastrarPeloServico('l-1', 'Zebu Genética', '65911110000', '52998224725');
        $boaVista = $this->cadastrarPeloServico('l-2', 'Agropecuária Boa Vista', '65999991234', '11222333000181');
        $arquivado = $this->cadastrarPeloServico('l-3', 'Fazenda Esquecida');
        app(FornecedorService::class)->arquivar($this->usuario, $this->fazenda, $arquivado->id, 'l-3-arq');

        app(FornecedorService::class)->cadastrar($mariazinha, $outraFazenda, 'Estância da Vizinha', '65977776666', null, 'l-4');
        Fornecedor::genericoDeAnimalRecebido();
        Fornecedor::create(['nome' => 'Ponte do Marketplace', 'fazenda_id' => $outraFazenda]);
        Fornecedor::create(['nome' => 'Fornecedor Geral Antigo']);

        $resposta = $this->auth()->getJson("/api/fornecedores?fazenda_id={$this->fazenda}");

        $resposta->assertOk();
        $this->assertSame(
            ['Agropecuária Boa Vista', 'Zebu Genética'],
            collect($resposta->json('fornecedores'))->pluck('nome')->all()
        );
        $resposta->assertJsonPath('fornecedores.0.id', $boaVista->id);
        $resposta->assertJsonPath('fornecedores.0.telefone', '65999991234');
        $resposta->assertJsonPath('fornecedores.0.documento', '11222333000181');
        $resposta->assertJsonPath('fornecedores.0.arquivado_em', null);
        $resposta->assertJsonPath('fornecedores.1.id', $zebu->id);
        foreach (['Estância da Vizinha', 'Animal recebido em pagamento', 'Ponte do Marketplace', 'Fornecedor Geral Antigo', 'Fazenda Esquecida'] as $nome) {
            $this->assertStringNotContainsString($nome, $resposta->getContent());
        }
    }

    public function test_lista_com_incluir_arquivados_traz_tambem_os_arquivados_com_a_data(): void
    {
        $ativo = $this->cadastrarPeloServico('l-5', 'Boiadeiro Silva');
        $arquivado = $this->cadastrarPeloServico('l-6', 'Fazenda Esquecida');
        app(FornecedorService::class)->arquivar($this->usuario, $this->fazenda, $arquivado->id, 'l-6-arq');

        $resposta = $this->auth()->getJson("/api/fornecedores?fazenda_id={$this->fazenda}&incluir_arquivados=1");

        $resposta->assertOk();
        $porId = collect($resposta->json('fornecedores'))->keyBy('id');
        $this->assertCount(2, $porId);
        $this->assertNull($porId[$ativo->id]['arquivado_em']);
        $this->assertNotNull($porId[$arquivado->id]['arquivado_em']);
    }

    public function test_lista_conta_compras_de_animais_mais_compras_de_insumo_e_diz_se_pode_excluir(): void
    {
        $comCompras = $this->cadastrarPeloServico('l-7', 'Fazenda Primavera');
        $soInsumo = $this->cadastrarPeloServico('l-8', 'Casa do Sal');
        $soArrendamento = $this->cadastrarPeloServico('l-9', 'Terras do Norte');
        $semNada = $this->cadastrarPeloServico('l-10', 'Leilão do Vale');

        $compras = app(CompraService::class);
        $compras->registrar($this->usuario, $this->fazenda, $comCompras->id, [4100.00], '2026-11-02', 'lc-1');
        $compras->registrar($this->usuario, $this->fazenda, $comCompras->id, [3900.00, 4300.00], '2026-11-03', 'lc-2');
        $insumos = app(CompraInsumoService::class);
        $insumos->registrar($this->usuario, $this->fazenda, $comCompras->id, [['insumo_novo' => ['nome' => 'Ivermectina 500ml', 'unidade' => 'saco'], 'quantidade' => 4, 'valor_unitario' => 132.50]], '2026-11-04', 'li-1');
        $insumos->registrar($this->usuario, $this->fazenda, $soInsumo->id, [['insumo_novo' => ['nome' => 'Sal Mineral 30kg', 'unidade' => 'frasco'], 'quantidade' => 7, 'valor_unitario' => 89.90]], '2026-11-05', 'li-2');
        app(ArrendamentoService::class)->registrar($this->usuario, $this->fazenda, $soArrendamento->id, 36000.00, 'anual', '2026-11-05 08:00:00', '2028-11-05 08:00:00', 'la-1');

        $resposta = $this->auth()->getJson("/api/fornecedores?fazenda_id={$this->fazenda}");

        $porId = collect($resposta->json('fornecedores'))->keyBy('id');
        $this->assertSame(3, $porId[$comCompras->id]['quantidade_compras'], '2_compras_de_animais_mais_1_de_insumo');
        $this->assertFalse($porId[$comCompras->id]['pode_excluir']);
        $this->assertSame(1, $porId[$soInsumo->id]['quantidade_compras']);
        $this->assertFalse($porId[$soInsumo->id]['pode_excluir']);
        $this->assertSame(0, $porId[$soArrendamento->id]['quantidade_compras']);
        $this->assertFalse($porId[$soArrendamento->id]['pode_excluir'], 'arrendamento_tambem_impede_excluir');
        $this->assertSame(0, $porId[$semNada->id]['quantidade_compras']);
        $this->assertTrue($porId[$semNada->id]['pode_excluir']);
    }

    // ------------------------------------------------------------------- editar

    public function test_editar_devolve_200_com_o_fornecedor_atualizado(): void
    {
        $fornecedor = $this->cadastrarPeloServico('e-1', 'Casa do Gado', '65911112222');

        $resposta = $this->auth()->putJson("/api/fornecedores/{$fornecedor->id}", [
            'fazenda_id' => $this->fazenda,
            'nome' => 'Casa do Gado e Sal',
            'telefone' => '65933334444',
            'documento' => '52998224725',
            'chave_idempotencia' => 'http-edit-1',
        ]);

        $resposta->assertOk();
        $resposta->assertJsonPath('fornecedor.id', $fornecedor->id);
        $resposta->assertJsonPath('fornecedor.nome', 'Casa do Gado e Sal');
        $resposta->assertJsonPath('fornecedor.telefone', '65933334444');
        $resposta->assertJsonPath('fornecedor.documento', '52998224725');
        $this->assertSame(1, $this->eventos('fornecedor_editado'));
    }

    public function test_editar_com_dado_invalido_ou_fornecedor_arquivado_retorna_422_sem_efeito(): void
    {
        $fornecedor = $this->cadastrarPeloServico('e-2', 'Pasto Verde');
        $arquivado = $this->cadastrarPeloServico('e-3', 'Fazenda Antiga');
        app(FornecedorService::class)->arquivar($this->usuario, $this->fazenda, $arquivado->id, 'e-3-arq');

        $this->auth()->putJson("/api/fornecedores/{$fornecedor->id}", [
            'fazenda_id' => $this->fazenda, 'nome' => '', 'chave_idempotencia' => 'http-edit-2',
        ])->assertStatus(422);
        $this->auth()->putJson("/api/fornecedores/{$fornecedor->id}", [
            'fazenda_id' => $this->fazenda, 'nome' => 'Pasto Verde', 'documento' => '11.222.333/0001-82', 'chave_idempotencia' => 'http-edit-3',
        ])->assertStatus(422);
        $this->auth()->putJson("/api/fornecedores/{$arquivado->id}", [
            'fazenda_id' => $this->fazenda, 'nome' => 'Outro Nome', 'chave_idempotencia' => 'http-edit-4',
        ])->assertStatus(422);

        $this->assertSame('Pasto Verde', $fornecedor->fresh()->nome);
        $this->assertSame('Fazenda Antiga', $arquivado->fresh()->nome);
        $this->assertSame(0, $this->eventos('fornecedor_editado'));
    }

    // ------------------------------------------------- arquivar, reativar, excluir

    public function test_arquivar_e_reativar_devolvem_200_com_o_fornecedor(): void
    {
        $fornecedor = $this->cadastrarPeloServico('a-1', 'Sítio Dois Irmãos');

        $arquivado = $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/arquivar", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-arq-1',
        ]);
        $arquivado->assertOk();
        $arquivado->assertJsonPath('fornecedor.id', $fornecedor->id);
        $this->assertNotNull($arquivado->json('fornecedor.arquivado_em'));
        $this->assertNotNull($fornecedor->fresh()->arquivado_em);

        $reativado = $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/reativar", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-rea-1',
        ]);
        $reativado->assertOk();
        $reativado->assertJsonPath('fornecedor.arquivado_em', null);
        $this->assertNull($fornecedor->fresh()->arquivado_em);
        $this->assertSame(1, $this->eventos('fornecedor_arquivado'));
        $this->assertSame(1, $this->eventos('fornecedor_reativado'));
    }

    public function test_reenvio_do_arquivar_com_a_mesma_chave_devolve_200_sem_evento_novo(): void
    {
        $fornecedor = $this->cadastrarPeloServico('a-2', 'Fazenda Três Marias');
        $corpo = ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-arq-2'];

        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/arquivar", $corpo)->assertOk();
        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/arquivar", $corpo)->assertOk();

        $this->assertSame(1, $this->eventos('fornecedor_arquivado'));
    }

    public function test_arquivar_o_ja_arquivado_e_reativar_o_ativo_retornam_422(): void
    {
        $fornecedor = $this->cadastrarPeloServico('a-3', 'Estância Boa Esperança');

        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/reativar", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-rea-3',
        ])->assertStatus(422);

        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/arquivar", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-arq-3'])->assertOk();
        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/arquivar", ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-arq-3b'])->assertStatus(422);
    }

    public function test_excluir_devolve_200_com_excluido_true_e_apaga(): void
    {
        $fornecedor = $this->cadastrarPeloServico('x-1', 'Cadastro por Engano');

        $resposta = $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/excluir", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-exc-1',
        ]);

        $resposta->assertOk();
        $resposta->assertExactJson(['excluido' => true]);
        $this->assertNull(Fornecedor::find($fornecedor->id));
        $this->assertSame(1, $this->eventos('fornecedor_excluido'));
    }

    public function test_excluir_com_compra_retorna_422_com_a_orientacao_de_arquivar_e_nada_muda(): void
    {
        $fornecedor = $this->cadastrarPeloServico('x-2', 'Fazenda Primavera');
        app(CompraService::class)->registrar($this->usuario, $this->fazenda, $fornecedor->id, [2750.00], '2026-11-02', 'x-compra');

        $resposta = $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/excluir", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-exc-2',
        ]);

        $resposta->assertStatus(422);
        $this->assertStringContainsString('arquive em vez de excluir', $resposta->json('mensagem'));
        $this->assertNotNull(Fornecedor::find($fornecedor->id));
        $this->assertSame(0, $this->eventos('fornecedor_excluido'));
    }

    public function test_excluir_sem_a_chave_retorna_422_sem_efeito(): void
    {
        $fornecedor = $this->cadastrarPeloServico('x-3', 'Leilão do Vale');

        $this->auth()->postJson("/api/fornecedores/{$fornecedor->id}/excluir", ['fazenda_id' => $this->fazenda])->assertStatus(422);

        $this->assertNotNull(Fornecedor::find($fornecedor->id));
    }

    public function test_acoes_sobre_fornecedor_inexistente_retornam_422_nao_encontrado(): void
    {
        $corpo = ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'http-inexistente'];

        foreach (['arquivar', 'reativar', 'excluir'] as $acao) {
            $resposta = $this->auth()->postJson("/api/fornecedores/999999/{$acao}", $corpo);
            $resposta->assertStatus(422);
            $this->assertStringContainsStringIgnoringCase('não encontrado', $resposta->json('mensagem'));
        }
        $resposta = $this->auth()->putJson('/api/fornecedores/999999', $corpo + ['nome' => 'Fantasma']);
        $resposta->assertStatus(422);
        $this->assertStringContainsStringIgnoringCase('não encontrado', $resposta->json('mensagem'));
    }
}
