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
use App\Services\CompraService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Etapa 2, E3 (DA9): vaca comprada com a cria ao pé. Cada cria nasce ligada à
 * mãe da mesma compra (animais.mae_id, o mesmo vínculo do Nascimento), cada
 * uma com o seu valor e o seu item de compra.
 */
class CompraCriaAoPeTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $usuario;

    private int $fazenda;

    private int $fornecedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->fornecedor = Fornecedor::create(['nome' => 'Fazenda Marília', 'fazenda_dona_id' => $this->fazenda])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuario = $usuario->id;
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function enviar(array $grupos, string $chave = 'cria-1')
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/compras', [
            'fazenda_id' => $this->fazenda,
            'fornecedor_id' => $this->fornecedor,
            'data_compra' => '2026-12-01',
            'chave_idempotencia' => $chave,
            'grupos' => $grupos,
        ]);
    }

    private function reais(Animal $a): string
    {
        return number_format((float) $a->custo_aquisicao, 2, '.', '');
    }

    private function vacasComCria(): array
    {
        return [[
            'quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'preco_por_cabeca' => '4200.00',
            'cria' => ['sexo' => 'a_sexar', 'raca' => 'Nelore', 'preco_por_cabeca' => '1800.00'],
        ]];
    }

    public function test_tres_vacas_com_cria_cada_cria_com_a_mae_da_mesma_compra(): void
    {
        $this->enviar($this->vacasComCria())->assertStatus(201)->assertJsonPath('compra.valor_total', '18000.00');

        $this->assertSame(6, Animal::count());
        $this->assertSame(6, CompraItem::count());

        $vacas = Animal::where('categoria', 'adulto')->orderBy('id')->get();
        $crias = Animal::where('categoria', 'bezerro')->orderBy('id')->get();
        $this->assertCount(3, $vacas);
        $this->assertCount(3, $crias);

        foreach ($vacas as $i => $vaca) {
            $this->assertSame('femea', $vaca->sexo);
            $this->assertSame('4200.00', $this->reais($vaca));
            $this->assertSame('comprado', $vaca->tipo_origem);
            $this->assertNull($vaca->mae_id);

            $cria = $crias[$i];
            $this->assertSame($vaca->id, $cria->mae_id, 'cada cria aponta para a própria mãe');
            $this->assertSame('a_sexar', $cria->sexo);
            $this->assertSame('1800.00', $this->reais($cria));
            $this->assertSame('Nelore', $cria->raca);
            $this->assertSame('comprado', $cria->tipo_origem);
            $this->assertSame(
                $vaca->itensDeCompra()->sole()->compra_id,
                $cria->itensDeCompra()->sole()->compra_id
            );
        }
        $this->assertSame(3, $crias->pluck('mae_id')->unique()->count());
    }

    public function test_cria_com_valor_total_divide_com_os_centavos_no_ultimo_e_cria_macho(): void
    {
        $this->enviar([[
            'quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'jovem', 'preco_por_cabeca' => '3900.00',
            'cria' => ['sexo' => 'macho', 'valor_total' => '5000.00'],
        ]])->assertStatus(201);

        $crias = Animal::where('categoria', 'bezerro')->orderBy('id')->get();
        $this->assertSame(['1666.67', '1666.67', '1666.66'], $crias->map(fn ($a) => $this->reais($a))->all());
        $this->assertSame(['macho'], $crias->pluck('sexo')->unique()->all());
    }

    public function test_misturar_grupos_com_e_sem_cria_liga_cada_cria_a_mae_certa(): void
    {
        $this->enviar([
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'preco_por_cabeca' => '2100.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => '4333.00',
                'cria' => ['sexo' => 'femea', 'preco_por_cabeca' => '1777.00']],
        ])->assertStatus(201);

        $this->assertSame(4, Animal::count());
        $mae = Animal::where('categoria', 'adulto')->sole();
        $cria = Animal::where('categoria', 'bezerro')->sole();
        $this->assertSame($mae->id, $cria->mae_id);
        $this->assertSame('femea', $cria->sexo);
        $this->assertSame(2, Animal::whereNull('mae_id')->where('sexo', 'macho')->count());
    }

    #[DataProvider('maesInvalidas')]
    public function test_mae_que_nao_e_femea_jovem_ou_adulta_e_recusada_sem_efeito(string $sexo, string $categoria): void
    {
        $this->enviar([[
            'quantidade' => 2, 'sexo' => $sexo, 'categoria' => $categoria, 'preco_por_cabeca' => '4000.00',
            'cria' => ['sexo' => 'a_sexar', 'preco_por_cabeca' => '1500.00'],
        ]])->assertStatus(422);

        $this->assertSame(0, Compra::count());
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, CompraItem::count());
        $this->assertSame(0, EventoDominio::count());
    }

    public static function maesInvalidas(): array
    {
        return [
            'macho adulto' => ['macho', 'adulto'],
            'a sexar adulta' => ['a_sexar', 'adulto'],
            'femea bezerra' => ['femea', 'bezerro'],
        ];
    }

    public function test_cria_com_dois_precos_ou_sem_preco_e_recusada(): void
    {
        $grupo = $this->vacasComCria()[0];
        $grupo['cria']['valor_total'] = '5400.00';
        $this->enviar([$grupo])->assertStatus(422);

        $grupo = $this->vacasComCria()[0];
        unset($grupo['cria']['preco_por_cabeca']);
        $this->enviar([$grupo], 'cria-2')->assertStatus(422);

        $this->assertSame(0, Animal::count());
    }

    public function test_limite_de_mil_animais_conta_as_crias(): void
    {
        // 501 pares = 1.002 animais.
        $this->enviar([[
            'quantidade' => 501, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => '4000.00',
            'cria' => ['sexo' => 'a_sexar', 'preco_por_cabeca' => '1500.00'],
        ]])->assertStatus(422);
        $this->assertSame(0, Animal::count());

        // 500 pares = 1.000 animais.
        $this->enviar([[
            'quantidade' => 500, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => '4000.00',
            'cria' => ['sexo' => 'a_sexar', 'preco_por_cabeca' => '1500.00'],
        ]], 'cria-limite')->assertStatus(201);
        $this->assertSame(1000, Animal::count());
        $this->assertSame(500, Animal::whereNotNull('mae_id')->count());
    }

    public function test_reenvio_nao_duplica_as_crias(): void
    {
        $this->enviar($this->vacasComCria(), 'cria-reenvio')->assertStatus(201);
        $this->enviar($this->vacasComCria(), 'cria-reenvio')->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(6, Animal::count());
        $this->assertSame(3, Animal::whereNotNull('mae_id')->count());
    }

    // --- o serviço direto: o item estruturado e o mae_indice ---

    private function registrarDireto(array $itens, string $chave = 'direto-1'): array
    {
        return app(CompraService::class)->registrar($this->usuario, $this->fazenda, $this->fornecedor, $itens, '2026-12-01', $chave);
    }

    public function test_servico_aceita_item_estruturado_e_numero_na_mesma_compra(): void
    {
        $r = $this->registrarDireto([
            ['valor' => '4210.10', 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'mae_indice' => null],
            ['valor' => '1790.30', 'sexo' => 'macho', 'categoria' => 'bezerro', 'raca' => 'Gir', 'mae_indice' => 0],
            2999.99,
        ]);

        $this->assertEqualsWithDelta(9000.39, (float) $r['valor_total'], 0.001);
        [$mae, $cria, $solto] = $r['animais'];
        $this->assertSame($mae->id, $cria->fresh()->mae_id);
        $this->assertSame('a_sexar', $solto->fresh()->sexo);
        $this->assertNull($solto->fresh()->categoria);
        $this->assertSame('comprado', $solto->fresh()->tipo_origem);
    }

    #[DataProvider('indicesInvalidos')]
    public function test_servico_recusa_mae_indice_invalido(array $itens): void
    {
        try {
            $this->registrarDireto($itens);
            $this->fail('devia recusar');
        } catch (DomainException $e) {
            $this->assertSame(0, Animal::count());
            $this->assertSame(0, Compra::count());
        }
    }

    public static function indicesInvalidos(): array
    {
        $vaca = ['valor' => '4000.00', 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => null, 'mae_indice' => null];
        $cria = fn ($indice) => ['valor' => '1500.00', 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => null, 'mae_indice' => $indice];

        return [
            'indice que vem depois' => [[$cria(1), $vaca]],
            'indice para si mesmo' => [[$vaca, $cria(1)]],
            'indice inexistente' => [[$vaca, $cria(7)]],
            'mae macho' => [[['valor' => '4000.00', 'sexo' => 'macho', 'categoria' => 'adulto', 'raca' => null, 'mae_indice' => null], $cria(0)]],
            'mae bezerra' => [[['valor' => '4000.00', 'sexo' => 'femea', 'categoria' => 'bezerro', 'raca' => null, 'mae_indice' => null], $cria(0)]],
            'mae que e numero' => [[4000.0, $cria(0)]],
        ];
    }
}
