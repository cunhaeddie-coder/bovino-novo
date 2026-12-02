<?php

namespace Tests\Feature\VerticalCompra;

use App\Models\Animal;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Etapa 2, item 3 (DA9): a Compra por grupos grava um animal por cabeça, com o
 * próprio custo, o próprio item, o sexo, a categoria e a raça do grupo, e a
 * origem "comprado". Valores diferentes entre os grupos.
 */
class CompraPorGruposTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->fornecedor = Fornecedor::create(['nome' => 'Fazenda Marília', 'fazenda_dona_id' => $this->fazenda])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function corpo(array $extra, string $chave = 'grupos-1'): array
    {
        return array_merge([
            'fazenda_id' => $this->fazenda,
            'fornecedor_id' => $this->fornecedor,
            'data_compra' => '2026-12-01',
            'chave_idempotencia' => $chave,
        ], $extra);
    }

    private function enviar(array $corpo)
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/compras', $corpo);
    }

    private function semEfeito(): void
    {
        $this->assertSame(0, Compra::count());
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, CompraItem::count());
        $this->assertSame(0, EventoDominio::count());
    }

    private function reais(Animal $a): string
    {
        return number_format((float) $a->custo_aquisicao, 2, '.', '');
    }

    public function test_quarenta_machos_por_cabeca_e_tres_femeas_por_total_com_os_centavos_no_ultimo(): void
    {
        $r = $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 40, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2350.00'],
            ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Nelore', 'valor_total' => '10000.00'],
        ]]));

        $r->assertStatus(201)
            ->assertJsonPath('reenvio_detectado', false)
            ->assertJsonPath('compra.valor_total', '104000.00');

        $compra = Compra::sole();
        $this->assertSame(43, Animal::count());
        $this->assertSame(43, CompraItem::where('compra_id', $compra->id)->count());

        $machos = Animal::where('sexo', 'macho')->get();
        $this->assertCount(40, $machos);
        foreach ($machos as $m) {
            $this->assertSame('2350.00', $this->reais($m));
            $this->assertSame('jovem', $m->categoria);
            $this->assertSame('Nelore', $m->raca);
            $this->assertSame('comprado', $m->tipo_origem);
            $this->assertNull($m->lote_id);
            $this->assertSame('ativo', $m->status);
        }

        $femeas = Animal::where('sexo', 'femea')->orderBy('id')->get();
        $this->assertSame(['3333.33', '3333.33', '3333.34'], $femeas->map(fn ($a) => $this->reais($a))->all());
        foreach ($femeas as $f) {
            $this->assertSame('comprado', $f->tipo_origem);
            $item = CompraItem::where('animal_id', $f->id)->sole();
            $this->assertSame((float) $f->custo_aquisicao, (float) $item->valor);
        }
    }

    public function test_cada_animal_com_o_proprio_custo_em_grupos_de_valores_diferentes(): void
    {
        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Angus', 'preco_por_cabeca' => '3120.50'],
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'preco_por_cabeca' => '9875.25'],
        ]]))->assertStatus(201);

        $custos = Animal::all()->map(fn ($a) => (float) $a->custo_aquisicao)->all();
        sort($custos);
        $this->assertSame([3120.50, 3120.50, 9875.25], $custos);
        $this->assertEqualsWithDelta(16116.25, (float) Compra::sole()->valor_total, 0.001);
        $reprodutor = Animal::where('categoria', 'reprodutor')->sole();
        $this->assertNull($reprodutor->raca);
        $this->assertSame('macho', $reprodutor->sexo);
    }

    public function test_reenvio_com_a_mesma_chave_nao_cria_de_novo(): void
    {
        $corpo = $this->corpo(['grupos' => [
            ['quantidade' => 3, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '1500.00'],
        ]], 'grupos-reenvio');

        $this->enviar($corpo)->assertStatus(201);
        $this->enviar($corpo)->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(1, Compra::count());
        $this->assertSame(3, Animal::count());
        $this->assertSame(3, CompraItem::count());
    }

    public function test_valores_por_animal_continua_valendo_e_da_animal_a_sexar_sem_categoria_comprado(): void
    {
        $this->enviar($this->corpo(['valores_por_animal' => [5000, 7500.50]]))->assertStatus(201)
            ->assertJsonPath('compra.valor_total', '12500.50');

        $this->assertSame(2, Animal::count());
        foreach (Animal::all() as $a) {
            $this->assertSame('a_sexar', $a->sexo);
            $this->assertNull($a->categoria);
            $this->assertNull($a->raca);
            $this->assertSame('comprado', $a->tipo_origem);
        }
    }

    public function test_grupos_e_valores_por_animal_juntos_sao_recusados(): void
    {
        $this->enviar($this->corpo([
            'valores_por_animal' => [1000],
            'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '1000.00']],
        ]))->assertStatus(422);

        $this->semEfeito();
    }

    public function test_sem_grupos_nem_valores_por_animal_e_recusado(): void
    {
        $this->enviar($this->corpo([]))->assertStatus(422);
        $this->semEfeito();
    }

    public function test_reprodutor_so_macho_e_o_erro_aponta_o_grupo(): void
    {
        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '2100.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'reprodutor', 'preco_por_cabeca' => '8000.00'],
        ]]))->assertStatus(422)->assertJsonFragment(['mensagem' => 'Grupo 2: reprodutor é só macho.']);

        $this->semEfeito();
    }

    public function test_recusa_no_ultimo_grupo_nao_deixa_efeito_parcial(): void
    {
        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 5, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '2000.00'],
            ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'jovem', 'valor_total' => '0.02'],
        ]]))->assertStatus(422);

        $this->semEfeito();
    }

    public function test_grupo_com_preco_por_cabeca_e_valor_total_juntos_e_recusado(): void
    {
        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '2000.00', 'valor_total' => '4000.00'],
        ]]))->assertStatus(422);

        $this->semEfeito();
    }

    public function test_limite_de_mil_animais_e_aceito_e_mil_e_um_recusado(): void
    {
        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 1001, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '100.00'],
        ]], 'limite-a'))->assertStatus(422);
        $this->semEfeito();

        $this->enviar($this->corpo(['grupos' => [
            ['quantidade' => 600, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '100.00'],
            ['quantidade' => 400, 'sexo' => 'femea', 'categoria' => 'jovem', 'preco_por_cabeca' => '150.00'],
        ]], 'limite-b'))->assertStatus(201);
        $this->assertSame(1000, Animal::count());
        $this->assertEqualsWithDelta(120000.00, (float) Compra::sole()->valor_total, 0.001);
    }

    #[DataProvider('gruposInvalidos')]
    public function test_grupo_invalido_e_recusado_sem_efeito(array $grupo): void
    {
        $this->enviar($this->corpo(['grupos' => [$grupo]]))->assertStatus(422);
        $this->semEfeito();
    }

    public static function gruposInvalidos(): array
    {
        return [
            'sem categoria' => [['quantidade' => 1, 'sexo' => 'macho', 'preco_por_cabeca' => '100.00']],
            'sexo fora da lista' => [['quantidade' => 1, 'sexo' => 'boi', 'categoria' => 'jovem', 'preco_por_cabeca' => '100.00']],
            'quantidade zero' => [['quantidade' => 0, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '100.00']],
            'preco zero' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '0.00']],
            'preco com 3 casas' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '100.001']],
            'sem preco' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem']],
        ];
    }
}
