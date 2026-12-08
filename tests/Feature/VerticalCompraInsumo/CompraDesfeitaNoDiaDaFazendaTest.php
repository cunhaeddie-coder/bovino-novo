<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Titular;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\Concerns\VigiaOHorarioForaDaTransacao;
use Tests\TestCase;

/**
 * DAr12 (DH1) e DAr13 (FZ4): a compra de insumo desfeita fica no dia da fazenda, no horário do
 * estado dela, na linha do insumo, na lista de compras e na recusa de desfazer de novo.
 * Três fazendas no mesmo teste (Goiás, Mato Grosso do Sul e Acre), com quantidade e valor
 * diferentes em cada uma (R3).
 */
class CompraDesfeitaNoDiaDaFazendaTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;
    use VigiaOHorarioForaDaTransacao;

    /** @return array<string, array{string, string, string, string}> */
    public static function relogios(): array
    {
        return self::osQuatroRelogios();
    }

    #[DataProvider('relogios')]
    public function test_a_compra_desfeita_cai_no_dia_de_cada_fazenda(string $instante, string $goias, string $ms, string $acre): void
    {
        $fazendas = $this->tresFazendas();
        $esperado = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];
        // quantidade e valor diferentes em cada fazenda
        $compras = ['goias' => [7, 12.40], 'ms' => [5, 14.10], 'acre' => [9, 11.75]];

        foreach ($fazendas as $chave => $fazenda) {
            if ($chave === 'donos') {
                continue;
            }
            $titular = Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf']);
            $fazenda->update(['titular_id' => $titular->id]);
        }

        foreach ($esperado as $chave => $dia) {
            $fazenda = $fazendas[$chave]->id;
            $token = $fazendas['donos'][$chave]->createToken('teste')->plainTextToken;
            [$quantidade, $valor] = $compras[$chave];
            $fornecedor = Fornecedor::create(['nome' => "Casa {$chave}", 'fazenda_dona_id' => $fazenda])->id;
            $api = function () use ($token) {
                $this->app['auth']->forgetGuards(); // o guard guarda o usuário da requisição anterior

                return $this->withHeader('Authorization', "Bearer {$token}");
            };

            $this->travelTo(Carbon::parse($instante, 'UTC'));
            $resposta = $api()->postJson('/api/compras-insumo', [
                'fazenda_id' => $fazenda,
                'fornecedor_id' => $fornecedor,
                'itens' => [['insumo_novo' => ['nome' => "Vermífugo {$chave}", 'unidade' => 'frasco'], 'quantidade' => $quantidade, 'valor_unitario' => $valor]],
                'data_compra' => '2026-12-05 09:00:00',
                'chave_idempotencia' => "compra-{$chave}",
            ])->assertStatus(201);
            $compra = $resposta->json('compra.id');
            $insumo = $resposta->json('compra.itens.0.insumo_id') ?? Insumo::where('fazenda_id', $fazenda)->firstOrFail()->id;

            $api()->postJson("/api/compras-insumo/{$compra}/desfazer", [
                'fazenda_id' => $fazenda,
                'chave_idempotencia' => "desfaz-{$chave}",
            ])->assertStatus(201);

            $linha = collect($api()->getJson("/api/insumos/{$insumo}?fazenda_id={$fazenda}")->assertStatus(200)->json('movimentos'))
                ->firstWhere('tipo', 'compra_desfeita');
            $this->assertSame($dia, $linha['data'], "linha do insumo em {$chave}");
            $this->assertSame(number_format(-$quantidade, 2, '.', ''), $linha['quantidade']);

            $api()->getJson("/api/compras-insumo?fazenda_id={$fazenda}")
                ->assertStatus(200)->assertJsonPath('compras.0.desfeita.em', $dia);

            $diaBr = Carbon::createFromFormat('!Y-m-d', $dia)->format('d/m/Y');
            $api()->postJson("/api/compras-insumo/{$compra}/desfazer", [
                'fazenda_id' => $fazenda,
                'chave_idempotencia' => "desfaz-outra-{$chave}",
            ])->assertStatus(422)->assertJsonPath('mensagem', "Esta compra já foi desfeita em {$diaBr}.");
        }
    }
}
