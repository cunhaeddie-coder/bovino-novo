<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Models\Venda;
use App\Services\AuthService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CV2 = A (14/12/2026): a venda guarda a marca do custo pelo cadastro do animal:
 * `custo_e_estimativa` por item, `custo_estimados` e `custo_pendentes` na venda.
 *
 * Desde o CV1 (14/12/2026) a venda recusa o pendente: aqui o pendente é a venda de antes do CV1 (DCV6). O animal nasce
 * estimado, é vendido e a marca volta a falso direto no banco, como ficou nas vendas gravadas antes do item.
 */
class VendaMarcaDeCustoHttpTest extends TestCase
{
    use RefreshDatabase;

    private int $fazendaA;

    private int $fazendaB;

    private int $donoA;

    private int $donoB;

    private string $tokenA;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        // As vendas daqui têm data fixa: o hoje do teste é o da mais nova (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-12 15:00:00', 'UTC'));
        $this->fazendaA = $this->fazenda('Sítio Primavera');
        $this->fazendaB = $this->fazenda('Fazenda Serra Azul');
        $this->donoA = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123')->id;
        $this->donoB = app(AuthService::class)->registrar('Beto', 'beto@x.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->donoB, 'fazenda_id' => $this->fazendaB, 'papel' => 'dono']);
        $this->tokenA = Usuario::where('email', 'ana@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
        $this->tokenB = Usuario::where('email', 'beto@x.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function fazenda(string $nome): int
    {
        $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);

        return Fazenda::create(['nome' => $nome, 'estado' => 'MT', 'titular_id' => $titular->id])->id;
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function animal(int $fazenda, float $custo, array $extra = []): Animal
    {
        return Animal::create(array_merge(['fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo'], $extra));
    }

    private function vender(array $animais, float $valor, string $data, string $chave): Venda
    {
        return app(VendaService::class)->registrar(
            $this->donoA, $this->fazendaA, array_map(fn ($a) => $a->id, $animais), $valor, $data, $chave
        )['venda'];
    }

    private function nascido(float $custo, string $categoria, bool $estimativa = false): Animal
    {
        return $this->animal($this->fazendaA, $custo, ['tipo_origem' => 'nascido_na_fazenda', 'categoria' => $categoria, 'custo_e_estimativa' => $estimativa]);
    }

    /** Simula a venda gravada antes do CV1: o animal pendente já vendido (a venda não aceita mais vendê-lo pendente). */
    private function vendidoComCustoPendente(string $categoria, float $custo, array $outros, float $valor, string $data, string $chave): Venda
    {
        $pendente = $this->nascido($custo, $categoria, true);
        $venda = $this->vender([...$outros, $pendente], $valor, $data, $chave);
        DB::table('animais')->where('id', $pendente->id)->update(['custo_e_estimativa' => false, 'custo_aquisicao' => 0]);
        DB::table('venda_animal')->where('venda_id', $venda->id)->where('animal_id', $pendente->id)->update(['custo' => 0]);

        return $venda;
    }

    public function test_venda_com_comprado_estimado_e_pendente_conta_cada_marca_no_detalhe_e_na_lista(): void
    {
        $comprado = $this->animal($this->fazendaA, 2730.00, ['tipo_origem' => 'comprado', 'categoria' => 'boi']);
        $estimado = $this->nascido(1950.00, 'jovem', true);
        $venda = $this->vendidoComCustoPendente('jovem', 1640.00, [$comprado, $estimado], 9000.00, '2026-12-10', 'cv2-tres');
        $pendente = Animal::where('categoria', 'jovem')->where('custo_aquisicao', 0)->firstOrFail();

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $r->assertJsonPath('venda.custo_estimados', 1)->assertJsonPath('venda.custo_pendentes', 1);
        $itens = collect($r->json('venda.animais'))->keyBy('id');
        $this->assertFalse($itens[$comprado->id]['custo_e_estimativa']);
        $this->assertTrue($itens[$estimado->id]['custo_e_estimativa']);
        $this->assertFalse($itens[$pendente->id]['custo_e_estimativa']);
        $this->assertSame('1950.00', $itens[$estimado->id]['custo']);

        $lista = collect($this->como($this->tokenA)->getJson("/api/vendas?fazenda_id={$this->fazendaA}")->assertOk()->json('vendas'))->firstWhere('id', $venda->id);
        $this->assertSame(1, $lista['custo_estimados']);
        $this->assertSame(1, $lista['custo_pendentes']);
    }

    public function test_venda_so_com_o_comprado_tem_zero_estimados_e_zero_pendentes(): void
    {
        $comprado = $this->animal($this->fazendaA, 3410.00, ['tipo_origem' => 'comprado', 'categoria' => 'boi']);
        $venda = $this->vender([$comprado], 4100.00, '2026-12-11', 'cv2-um');

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();
        $r->assertJsonPath('venda.custo_estimados', 0)->assertJsonPath('venda.custo_pendentes', 0)
            ->assertJsonPath('venda.animais.0.custo_e_estimativa', false);

        $lista = collect($this->como($this->tokenA)->getJson("/api/vendas?fazenda_id={$this->fazendaA}")->json('vendas'))->firstWhere('id', $venda->id);
        $this->assertSame(0, $lista['custo_estimados']);
        $this->assertSame(0, $lista['custo_pendentes']);
    }

    public function test_bezerro_de_custo_zero_nao_conta_como_pendente(): void
    {
        $bezerro = $this->nascido(0.00, 'bezerro');
        $venda = $this->vendidoComCustoPendente('jovem', 1470.00, [$bezerro], 2500.00, '2026-12-12', 'cv2-bezerro');

        $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk()
            ->assertJsonPath('venda.custo_pendentes', 1)->assertJsonPath('venda.custo_estimados', 0);
    }
}
