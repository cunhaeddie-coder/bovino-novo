<?php

namespace Tests\Feature\ApiLeituraApoio;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Leitura de apoio pras 4 telas da fatia vertical de frontend (Animal,
 * Fornecedor, Insumo) — nunca escreve, isolamento por Fazenda igual a todo
 * Service de domínio (INV-029). Nenhum fato de domínio novo, só exposição
 * HTTP de dados já existentes.
 */
class LeituraApoioHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    public function test_listar_animais_ativos_via_http(): void
    {
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3000, 'status' => 'ativo']);
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3000, 'status' => 'vendido']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&status=ativo");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('animais'));
    }

    public function test_listar_animais_de_outra_fazenda_e_recusado(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra Fazenda'])->id;

        $this->auth()->getJson("/api/animais?fazenda_id={$outraFazenda}")->assertStatus(422);
    }

    public function test_filtrar_animais_por_categoria_finalidade_raca_e_origem_via_http(): void
    {
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 4200, 'status' => 'ativo', 'categoria' => 'vaca', 'finalidade' => 'cria', 'raca' => 'Angus', 'tipo_origem' => 'comprado']);
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 8500, 'status' => 'ativo', 'categoria' => 'touro', 'finalidade' => 'reproducao', 'raca' => 'Nelore', 'tipo_origem' => 'comprado']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&raca=Angus");
        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('animais'));
        $this->assertSame('vaca', $resposta->json('animais.0.categoria'));
    }

    public function test_filtrar_animais_por_lote_via_http(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote de teste']);
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => 3000, 'status' => 'ativo']);
        Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3000, 'status' => 'ativo']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&lote_id={$lote->id}");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('animais'));
    }

    public function test_listar_fornecedores_via_http(): void
    {
        Fornecedor::create(['nome' => 'Fazenda Marília', 'fazenda_dona_id' => $this->fazenda]);
        Fornecedor::create(['nome' => 'Geral antigo']);

        $resposta = $this->auth()->getJson("/api/fornecedores?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('fornecedores'));
    }

    public function test_listar_insumos_via_http(): void
    {
        Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sal Mineral 25kg', 'quantidade' => 100]);

        $resposta = $this->auth()->getJson("/api/insumos?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('insumos'));
    }

    public function test_listar_lotes_com_custo_medio_calculado_via_http(): void
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote de teste']);
        foreach ([3000, 4200, 5000, 6200] as $custo) {
            Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote->id, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
        }

        $resposta = $this->auth()->getJson("/api/lotes?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('lotes'));
        $this->assertEquals(4600, $resposta->json('lotes.0.custo_medio'));
        $this->assertEquals(18400, $resposta->json('lotes.0.custo_total'));
        $this->assertEquals(4, $resposta->json('lotes.0.qtd_animais'));
    }

    public function test_listar_lotes_de_outra_fazenda_e_recusado(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra Fazenda'])->id;

        $this->auth()->getJson("/api/lotes?fazenda_id={$outraFazenda}")->assertStatus(422);
    }

    public function test_leitura_de_apoio_sem_token_retorna_401(): void
    {
        $this->getJson("/api/fornecedores?fazenda_id={$this->fazenda}")->assertStatus(401);
    }
}
