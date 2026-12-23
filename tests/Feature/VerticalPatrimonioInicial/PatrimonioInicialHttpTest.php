<?php

namespace Tests\Feature\VerticalPatrimonioInicial;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapa 2, DA8 e DA12: o contrato HTTP do rebanho existente. Os grupos da
 * leitura são os declarados; o detalhe da venda diz a origem
 * patrimonio_inicial.
 */
class PatrimonioInicialHttpTest extends TestCase
{
    use RefreshDatabase;

    private int $fazendaA;

    private int $fazendaB;

    private int $donoA;

    private string $tokenA;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        // As vendas daqui têm data fixa: o hoje do teste é o da mais nova (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-15 15:00:00', 'UTC'));
        $this->fazendaA = $this->fazenda('Sítio Primavera');
        $this->fazendaB = $this->fazenda('Fazenda Serra Azul');
        $this->donoA = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123')->id;
        $donoB = app(AuthService::class)->registrar('Beto', 'beto@x.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $this->donoA, 'fazenda_id' => $this->fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $donoB, 'fazenda_id' => $this->fazendaB, 'papel' => 'dono']);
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

    private function corpo(array $extra = []): array
    {
        return array_merge([
            'fazenda_id' => $this->fazendaA,
            'data_referencia' => '2026-12-01',
            'chave_idempotencia' => 'rebanho-http-1',
            'grupos' => [
                ['quantidade' => 120, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4800.00'],
                ['quantidade' => 35, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'valor_por_cabeca' => '1650.00'],
            ],
        ], $extra);
    }

    public function test_registra_o_rebanho_existente_com_o_contrato_da_da8(): void
    {
        $r = $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(201);

        $r->assertJsonPath('reenvio_detectado', false);
        $r->assertJsonPath('entrada.data_referencia', '2026-12-01');
        $r->assertJsonPath('entrada.quantidade', 155);
        $r->assertJsonPath('entrada.valor_total_declarado', '633750.00');
        $this->assertSame(155, Animal::where('fazenda_id', $this->fazendaA)->where('tipo_origem', 'patrimonio_inicial')->count());
        $this->assertSame(35, Animal::where('sexo', 'a_sexar')->where('categoria', 'bezerro')->where('custo_aquisicao', '1650.00')->count());
    }

    public function test_reenvio_devolve_200_com_a_mesma_entrada(): void
    {
        $primeiro = $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(201);
        $r = $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertOk();

        $r->assertJsonPath('reenvio_detectado', true);
        $r->assertJsonPath('entrada.id', $primeiro->json('entrada.id'));
        $this->assertSame(155, Animal::count());
    }

    public function test_recusas_voltam_422_sem_efeito(): void
    {
        $semValor = $this->corpo(['grupos' => [['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto']]]);
        $zero = $this->corpo(['grupos' => [['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '0.00']]]);
        $reprodutora = $this->corpo(['grupos' => [['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'reprodutor', 'valor_por_cabeca' => '9000.00']]]);
        $muitos = $this->corpo(['grupos' => [['quantidade' => 1001, 'sexo' => 'femea', 'categoria' => 'adulto', 'valor_por_cabeca' => '2900.00']]]);

        foreach ([$semValor, $zero, $reprodutora, $muitos] as $corpo) {
            $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $corpo)->assertStatus(422);
        }
        $this->assertSame(0, Animal::count());
        $this->assertSame(0, DB::table('entradas_patrimonio_inicial')->count());
    }

    public function test_exige_login_e_relacao_com_a_fazenda(): void
    {
        $this->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(401);

        $this->como($this->tokenB)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(422);
        $this->assertSame(0, Animal::count());
    }

    public function test_leitura_traz_os_grupos_declarados_e_nao_muda_quando_o_sexo_e_informado_depois(): void
    {
        $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(201);
        $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo([
            'data_referencia' => '2026-12-03',
            'chave_idempotencia' => 'rebanho-http-2',
            'grupos' => [['quantidade' => 6, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Brahman', 'valor_por_cabeca' => '15250.00']],
        ]))->assertStatus(201);

        // o sexo dos 35 bezerros é informado depois: grava direto na coluna
        $ids = DB::table('animais')->where('fazenda_id', $this->fazendaA)->where('sexo', 'a_sexar')->orderBy('id')->pluck('id');
        $this->assertCount(35, $ids);
        DB::table('animais')->whereIn('id', $ids->take(18))->update(['sexo' => 'macho']);
        DB::table('animais')->whereIn('id', $ids->slice(18))->update(['sexo' => 'femea']);

        $r = $this->como($this->tokenA)->getJson("/api/patrimonio-inicial?fazenda_id={$this->fazendaA}")->assertOk();

        $entradas = collect($r->json('entradas'))->keyBy('data_referencia');
        $this->assertCount(2, $entradas);
        $primeira = $entradas['2026-12-01'];
        $this->assertSame(155, $primeira['quantidade']);
        $this->assertSame('633750.00', $primeira['valor_total_declarado']);
        $this->assertEquals([
            ['quantidade' => 120, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'valor_por_cabeca' => '4800.00'],
            ['quantidade' => 35, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => 'Nelore', 'valor_por_cabeca' => '1650.00'],
        ], $primeira['grupos']);
        $segunda = $entradas['2026-12-03'];
        $this->assertSame(6, $segunda['quantidade']);
        $this->assertSame('91500.00', $segunda['valor_total_declarado']);
        $this->assertEquals([
            ['quantidade' => 6, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'raca' => 'Brahman', 'valor_por_cabeca' => '15250.00'],
        ], $segunda['grupos']);
        // o animal em si já tem o sexo novo; só a entrada guarda o declarado
        $this->assertSame(18, Animal::where('fazenda_id', $this->fazendaA)->where('categoria', 'bezerro')->where('sexo', 'macho')->count());
    }

    public function test_leitura_de_outra_fazenda_nao_ve_o_rebanho_e_exige_relacao(): void
    {
        $this->getJson("/api/patrimonio-inicial?fazenda_id={$this->fazendaA}")->assertStatus(401);
        $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(201);

        $r = $this->como($this->tokenB)->getJson("/api/patrimonio-inicial?fazenda_id={$this->fazendaB}")->assertOk();
        $this->assertSame([], $r->json('entradas'));
        $this->como($this->tokenB)->getJson("/api/patrimonio-inicial?fazenda_id={$this->fazendaA}")->assertStatus(422);
    }

    public function test_venda_de_vaca_do_rebanho_existente_tem_cpv_declarado_e_origem_patrimonio_inicial(): void
    {
        $this->como($this->tokenA)->postJson('/api/patrimonio-inicial', $this->corpo())->assertStatus(201);
        $vaca = Animal::where('fazenda_id', $this->fazendaA)->where('sexo', 'femea')->orderBy('id')->firstOrFail();
        $bezerro = Animal::where('fazenda_id', $this->fazendaA)->where('categoria', 'bezerro')->orderBy('id')->firstOrFail();

        $venda = app(VendaService::class)->registrar(
            $this->donoA, $this->fazendaA, [$vaca->id, $bezerro->id], 7000, '2026-12-15 10:00:00', 'venda-rebanho'
        )['venda'];

        $r = $this->como($this->tokenA)->getJson("/api/vendas/{$venda->id}?fazenda_id={$this->fazendaA}")->assertOk();

        $r->assertJsonPath('venda.cpv', '6450.00');
        $this->assertSame(['4800.00', '1650.00'], array_column($r->json('venda.animais'), 'custo'));
        $r->assertJsonPath('venda.animais.0.origem.tipo', 'patrimonio_inicial');
        $r->assertJsonPath('venda.animais.0.origem.data', '2026-12-01');
        $r->assertJsonPath('venda.animais.1.origem.tipo', 'patrimonio_inicial');
    }
}
