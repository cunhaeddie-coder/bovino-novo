<?php

namespace Tests\Feature\VerticalVenda;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Kyc;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\TransferenciaFazendaService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DAr12 (DH3): a origem "Veio por transferência" do detalhe da venda mostra o dia da
 * fazenda em que a transferência caiu, o mesmo `data_saida` do animal na fazenda de origem.
 * À noite (21h a 24h de Brasília) o UTC já está no dia seguinte.
 */
class OrigemPorTransferenciaNoDiaDaFazendaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07'],
            'madrugada' => ['2026-12-08 03:30:00', '2026-12-08'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08'],
        ];
    }

    #[DataProvider('relogios')]
    public function test_a_origem_por_transferencia_traz_o_dia_da_fazenda_e_nao_o_de_utc(string $instante, string $dia): void
    {
        Carbon::setTestNow(Carbon::parse($instante, 'UTC'));

        $titular = Titular::create(['documento' => 'doc-transf', 'tipo_documento' => 'cpf']);
        Kyc::create(['titular_id' => $titular->id, 'status' => 'aprovado', 'verificado_em' => now()]);
        $fazendaA = Fazenda::create(['nome' => 'Sítio Origem', 'estado' => 'GO', 'titular_id' => $titular->id])->id;
        $fazendaB = Fazenda::create(['nome' => 'Fazenda Destino', 'estado' => 'GO', 'titular_id' => $titular->id])->id;
        $dono = app(AuthService::class)->registrar('Ana', 'ana@x.com', null, 'senha123')->id;
        Papel::create(['usuario_id' => $dono, 'fazenda_id' => $fazendaA, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $dono, 'fazenda_id' => $fazendaB, 'papel' => 'dono']);
        $token = Usuario::findOrFail($dono)->createToken('teste')->plainTextToken;

        $animal = Animal::create(['fazenda_id' => $fazendaA, 'lote_id' => null, 'custo_aquisicao' => 2350.00, 'status' => 'ativo']);

        app(TransferenciaFazendaService::class)->transferir($dono, $fazendaA, $fazendaB, [$animal->id], 'transf-dia');

        $diaDaSaida = Carbon::parse(DB::table('animais')->where('id', $animal->id)->value('data_saida'))->toDateString();
        $this->assertSame($dia, $diaDaSaida);

        $destino = DB::table('transferencia_animal')->where('animal_origem_id', $animal->id)->value('animal_destino_id');
        // A venda é de 09/12, depois da transferência: o hoje do teste vai para lá (a venda não aceita data depois de hoje).
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $venda = app(VendaService::class)->registrar($dono, $fazendaB, [$destino], 2780.00, '2026-12-09 10:00:00', 'venda-dia')['venda'];

        app('auth')->forgetGuards();
        $r = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/vendas/{$venda->id}?fazenda_id={$fazendaB}")->assertOk();

        $r->assertJsonPath('venda.animais.0.origem.tipo', 'transferencia');
        $r->assertJsonPath('venda.animais.0.origem.data', $diaDaSaida);
    }
}
