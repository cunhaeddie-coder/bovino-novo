<?php

namespace Tests\Feature\VerticalDesfazer;

use App\Models\Desfazer;
use App\Models\EventoDominio;
use App\Models\Fornecedor;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;
use Tests\TestCase;

/**
 * Etapa 4, pacote 1 (DE3, DE13): o que todo desfazer tem em comum, provado com o desfazer da
 * compra de animais: a linha em `desfazeres` com quem e quando, o "uma vez" e o reenvio no banco,
 * a guarda do modelo, o evento no histórico e o dia da fazenda. Valores diferentes em tudo (R3).
 */
class DesfazerComumTest extends TestCase
{
    use PreparaCompraDesfazivel;
    use RefreshDatabase;
    use TresHorarios;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    /** @return array<string, mixed> uma linha de `desfazeres` pronta para inserir, com o que muda de um teste para outro à parte */
    private function linha(array $troca = []): array
    {
        return $troca + [
            'fazenda_id' => $this->fazenda, 'tipo' => 'compra', 'registro_id' => 41, 'ocorrencia' => 1,
            'usuario_id' => $this->usuarioId, 'motivo' => null, 'detalhe' => null,
            'chave_idempotencia' => 'linha-1', 'created_at' => '2026-12-08 12:00:00',
        ];
    }

    public function test_grava_a_linha_com_quem_quando_o_que_e_a_chave(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes();

        $resposta = $this->desfazerCompra($c['compra'], 'desfaz-1');

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $linha = DB::table('desfazeres')->sole();
        $resposta->assertJsonPath('desfazer.id', $linha->id);
        $resposta->assertJsonPath('desfazer.tipo', 'compra');
        $this->assertSame($this->fazenda, (int) $linha->fazenda_id);
        $this->assertSame('compra', $linha->tipo);
        $this->assertSame($c['compra'], (int) $linha->registro_id);
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame($this->usuarioId, (int) $linha->usuario_id);
        $this->assertNull($linha->motivo);
        $this->assertSame('desfaz-1', $linha->chave_idempotencia);
        $this->assertSame('2026-12-08 15:00:00', substr((string) $linha->created_at, 0, 19));
        $this->assertSame($c['animais'], json_decode((string) $linha->detalhe, true)['animal_ids'], 'o detalhe diz o que foi desfeito');
    }

    public function test_o_motivo_e_opcional_e_fica_gravado_quando_vem(): void
    {
        $com = $this->comprarGarrotes('2026-12-03', 'compra-com-motivo');
        $sem = $this->comprarGarrotes('2026-12-04', 'compra-sem-motivo');

        $this->desfazerCompra($com['compra'], 'desfaz-com', ['motivo' => 'Lançada duas vezes por engano'])->assertStatus(201);
        $this->desfazerCompra($sem['compra'], 'desfaz-sem')->assertStatus(201);

        $this->assertSame('Lançada duas vezes por engano', DB::table('desfazeres')->where('registro_id', $com['compra'])->value('motivo'));
        $this->assertNull(DB::table('desfazeres')->where('registro_id', $sem['compra'])->value('motivo'));
    }

    public function test_o_evento_do_historico_diz_quem_desfez(): void
    {
        $c = $this->comprarGarrotes();

        $this->desfazerCompra($c['compra'], 'desfaz-evento')->assertStatus(201);

        $evento = EventoDominio::where('tipo', 'compra_desfeita')->sole();
        $this->assertSame('desfaz-evento:evento', $evento->chave_idempotencia);
        $this->assertSame($this->fazenda, $evento->fazenda_id);
        $this->assertSame($this->usuarioId, $evento->usuario_id);
        $this->assertSame($c['compra'], $evento->payload['compra_id']);
    }

    public function test_o_mesmo_pedido_de_novo_e_reenvio_pela_chave_e_nao_muda_nada(): void
    {
        $c = $this->comprarGarrotes();
        $primeira = $this->desfazerCompra($c['compra'], 'reenvio-1');
        $primeira->assertStatus(201);
        $antes = $this->retrato();

        $segunda = $this->desfazerCompra($c['compra'], 'reenvio-1');

        $segunda->assertStatus(200);
        $segunda->assertJsonPath('reenvio_detectado', true);
        $segunda->assertJsonPath('desfazer.id', $primeira->json('desfazer.id'));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_mesma_chave_em_outra_fazenda_e_outro_pedido(): void
    {
        $outra = $this->outraFazendaDoTitular();
        $fornecedorDaOutra = Fornecedor::create(['nome' => 'Casa Planalto', 'fazenda_dona_id' => $outra])->id;
        $daPrimeira = $this->comprarGarrotes('2026-12-03', 'compra-a');
        $daOutra = $this->comprarGarrotes('2026-12-04', 'compra-b', [
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir', 'preco_por_cabeca' => '4410.00'],
        ], $outra, $fornecedorDaOutra);

        $this->desfazerCompra($daPrimeira['compra'], 'mesma-chave')->assertStatus(201);
        $resposta = $this->desfazerCompra($daOutra['compra'], 'mesma-chave', [], $outra);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $this->assertSame(2, DB::table('desfazeres')->count());
        $this->assertSame([$this->fazenda, $outra], DB::table('desfazeres')->orderBy('id')->pluck('fazenda_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_desfazer_de_novo_com_outra_chave_diz_que_ja_foi_desfeito_e_o_banco_segura_o_uma_vez(): void
    {
        Carbon::setTestNow('2026-12-08 15:00:00');
        $c = $this->comprarGarrotes();
        $this->desfazerCompra($c['compra'], 'uma-vez-1')->assertStatus(201);
        $antes = $this->retrato();

        $resposta = $this->desfazerCompra($c['compra'], 'uma-vez-2');

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', 'Esta compra já foi desfeita em 08/12/2026.');
        $this->assertSame($antes, $this->retrato());

        // o "uma vez" está no banco: a mesma (tipo, registro, ocorrência) não entra duas vezes
        try {
            DB::table('desfazeres')->insert($this->linha(['registro_id' => $c['compra'], 'chave_idempotencia' => 'uma-vez-3']));
            $this->fail('a segunda linha da mesma compra devia ser recusada pelo banco');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    public function test_a_unique_do_uma_vez_aceita_outra_ocorrencia_e_outro_tipo(): void
    {
        DB::table('desfazeres')->insert($this->linha(['tipo' => 'compra', 'registro_id' => 41, 'ocorrencia' => 1, 'chave_idempotencia' => 'u-1']));

        // controle negativo: o pagamento desfeito mais de uma vez cabe pela ocorrência
        DB::table('desfazeres')->insert($this->linha(['tipo' => 'compra', 'registro_id' => 41, 'ocorrencia' => 2, 'chave_idempotencia' => 'u-2']));
        DB::table('desfazeres')->insert($this->linha(['tipo' => 'venda', 'registro_id' => 41, 'ocorrencia' => 1, 'chave_idempotencia' => 'u-3']));

        $this->assertSame(3, DB::table('desfazeres')->count());
    }

    public function test_a_unique_do_reenvio_vale_por_fazenda(): void
    {
        $outra = $this->outraFazendaDoTitular();
        DB::table('desfazeres')->insert($this->linha(['registro_id' => 41, 'chave_idempotencia' => 'chave-repetida']));

        try {
            DB::table('desfazeres')->insert($this->linha(['registro_id' => 42, 'chave_idempotencia' => 'chave-repetida']));
            $this->fail('a mesma chave na mesma fazenda devia ser recusada pelo banco');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        // controle negativo: em outra fazenda a chave é outra coisa
        DB::table('desfazeres')->insert($this->linha(['fazenda_id' => $outra, 'registro_id' => 43, 'chave_idempotencia' => 'chave-repetida']));
        $this->assertSame(2, DB::table('desfazeres')->count());
    }

    public function test_a_guarda_do_modelo_confere_o_tipo_na_lista_e_o_registro_na_mesma_fazenda(): void
    {
        $outra = $this->outraFazendaDoTitular();
        $fornecedorDaOutra = Fornecedor::create(['nome' => 'Casa Planalto', 'fazenda_dona_id' => $outra])->id;
        $minha = $this->comprarGarrotes('2026-12-03', 'compra-minha');
        $alheia = $this->comprarGarrotes('2026-12-04', 'compra-alheia', [
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '3120.00'],
        ], $outra, $fornecedorDaOutra);

        $this->assertContains('compra', Desfazer::TIPOS);
        $criado = Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'compra', 'registro_id' => $minha['compra'], 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'guarda-ok']);
        $this->assertSame($minha['compra'], (int) $criado->registro_id);

        try {
            Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'tipo_que_nao_existe', 'registro_id' => $minha['compra'], 'ocorrencia' => 2, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'guarda-tipo']);
            $this->fail('o tipo fora da lista devia ser recusado');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(LogicException::class);
        Desfazer::create(['fazenda_id' => $this->fazenda, 'tipo' => 'compra', 'registro_id' => $alheia['compra'], 'ocorrencia' => 1, 'usuario_id' => $this->usuarioId, 'chave_idempotencia' => 'guarda-fazenda']);
    }

    public function test_so_dono_e_gerente_desfazem_e_quem_nao_e_da_fazenda_recebe_a_recusa_uniforme(): void
    {
        $c = $this->comprarGarrotes();
        $estranho = app(AuthService::class)->registrar('Carlos Lima', 'carlos@outra.com', null, 'senha123');
        $tokenDele = Usuario::findOrFail($estranho->id)->createToken('teste')->plainTextToken;
        $antes = $this->retrato();

        $this->app['auth']->forgetGuards();
        $deFora = $this->withHeader('Authorization', "Bearer {$tokenDele}")->postJson("/api/compras/{$c['compra']}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'de-fora',
        ]);
        $inexistente = $this->auth()->postJson('/api/compras/987654/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'inexistente']);

        $deFora->assertStatus(422);
        $inexistente->assertStatus(422);
        $this->assertSame($antes, $this->retrato());

        Papel::create(['usuario_id' => $estranho->id, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$tokenDele}")->postJson("/api/compras/{$c['compra']}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'gerente-desfaz',
        ])->assertStatus(201);
        $this->assertSame($estranho->id, (int) DB::table('desfazeres')->sole()->usuario_id);
    }

    public function test_sem_token_retorna_401(): void
    {
        $this->postJson('/api/compras/1/desfazer', ['fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'x'])->assertStatus(401);
    }

    public function test_a_chave_e_obrigatoria(): void
    {
        $c = $this->comprarGarrotes();

        $this->auth()->postJson("/api/compras/{$c['compra']}/desfazer", ['fazenda_id' => $this->fazenda])->assertStatus(422);

        $this->assertSame(0, DB::table('desfazeres')->count());
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function relogios(): array
    {
        return self::osQuatroRelogios();
    }

    /** DAr12 e DAr13: "Desfeita em" é o dia da fazenda, não o do servidor (UTC). */
    #[DataProvider('relogios')]
    public function test_o_dia_do_desfazer_e_o_da_fazenda_de_cada_estado(string $instante, string $goias, string $ms, string $acre): void
    {
        $fazendas = $this->tresFazendas();
        $esperado = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];
        $precos = ['goias' => '3210.00', 'ms' => '2745.50', 'acre' => '4120.25'];

        foreach ($esperado as $chave => $dia) {
            $fazenda = $fazendas[$chave];
            $fazenda->update(['titular_id' => Titular::create(['documento' => uniqid('doc'), 'tipo_documento' => 'cpf'])->id]);
            $token = $fazendas['donos'][$chave]->createToken('teste')->plainTextToken;
            $fornecedor = Fornecedor::create(['nome' => "Casa {$chave}", 'fazenda_dona_id' => $fazenda->id])->id;
            $api = function () use ($token) {
                $this->app['auth']->forgetGuards();

                return $this->withHeader('Authorization', "Bearer {$token}");
            };

            $this->travelTo(Carbon::parse($instante, 'UTC'));
            $compra = $api()->postJson('/api/compras', [
                'fazenda_id' => $fazenda->id, 'fornecedor_id' => $fornecedor, 'data_compra' => '2026-12-01', 'chave_idempotencia' => "compra-{$chave}",
                'grupos' => [['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => $precos[$chave]]],
            ])->assertStatus(201)->json('compra.id');

            $api()->postJson("/api/compras/{$compra}/desfazer", ['fazenda_id' => $fazenda->id, 'chave_idempotencia' => "desfaz-{$chave}"])->assertStatus(201);

            $api()->getJson("/api/compras?fazenda_id={$fazenda->id}")->assertStatus(200)->assertJsonPath('compras.0.desfeita.em', $dia);
            $diaBr = Carbon::createFromFormat('!Y-m-d', $dia)->format('d/m/Y');
            $api()->postJson("/api/compras/{$compra}/desfazer", ['fazenda_id' => $fazenda->id, 'chave_idempotencia' => "desfaz-outra-{$chave}"])
                ->assertStatus(422)->assertJsonPath('mensagem', "Esta compra já foi desfeita em {$diaBr}.");
        }
    }
}
