<?php

namespace Tests\Feature\VerticalPastagemCurral;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Lote;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Exposição HTTP do módulo Pastagem/Curral, refeita para as rotas novas do
 * movimento (DAp7, PG04): o movimento, a prévia e o histórico saem de
 * /api/pastagem/movimentos; as rotas da troca (/api/trocas-piquete) não
 * existem mais. Nenhuma regra de domínio aqui: as regras do movimento estão
 * em tests/Feature/VerticalMovimentoPastagem.
 */
class PastagemCurralHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    /** @return array{0:int,1:int[]} lote e animais */
    private function loteComAnimais(int $quantidade): array
    {
        $lote = Lote::create(['fazenda_id' => $this->fazenda, 'nome' => 'Lote de teste'])->id;
        $ids = array_map(fn () => Animal::create(['fazenda_id' => $this->fazenda, 'lote_id' => $lote, 'custo_aquisicao' => 1800, 'status' => 'ativo'])->id, range(1, $quantidade));

        return [$lote, $ids];
    }

    public function test_mover_o_lote_via_http(): void
    {
        [$lote, $ids] = $this->loteComAnimais(3);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 1', 'dias_descanso' => 30]);

        $resposta = $this->auth()->postJson('/api/pastagem/movimentos', [
            'fazenda_id' => $this->fazenda,
            'data' => '2026-12-04',
            'chave_idempotencia' => 'mover-http-1',
            'selecao' => ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $piquete->id]],
        ]);

        $resposta->assertStatus(201);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonStructure(['movimento' => [
            'id', 'data', 'lote', 'usuario', 'carga', 'quantidade', 'destinos', 'origens', 'grupos',
            'reabertos', 'desfeito', 'pode_desfazer', 'motivo_nao_desfaz',
        ]]);
        $resposta->assertJsonPath('movimento.quantidade', 3);
        $resposta->assertJsonPath('movimento.lote.id', $lote);
        $this->assertSame($piquete->id, (int) DB::table('animais')->where('id', $ids[0])->value('piquete_id'));
    }

    public function test_desfazer_o_movimento_via_http(): void
    {
        [$lote, $ids] = $this->loteComAnimais(2);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 7', 'dias_descanso' => 25]);
        $movimento = (int) $this->auth()->postJson('/api/pastagem/movimentos', [
            'fazenda_id' => $this->fazenda, 'data' => '2026-12-03', 'chave_idempotencia' => 'mover-http-7',
            'selecao' => ['tipo' => 'lote', 'lote_id' => $lote, 'de_piquete_id' => null, 'de_sem_piquete' => false],
            'destinos' => [['piquete_id' => $piquete->id]],
        ])->assertStatus(201)->json('movimento.id');

        $resposta = $this->auth()->postJson("/api/pastagem/movimentos/{$movimento}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfazer-http-7',
        ]);

        $resposta->assertStatus(200);
        $resposta->assertJsonPath('reenvio_detectado', false);
        $resposta->assertJsonPath('movimento.id', $movimento);
        $this->assertNotNull($resposta->json('movimento.desfeito'));
        $this->assertNull(DB::table('animais')->where('id', $ids[0])->value('piquete_id'));
    }

    public function test_previa_via_http_nao_grava(): void
    {
        [$lote] = $this->loteComAnimais(2);
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 1', 'dias_descanso' => 30]);

        $resposta = $this->auth()->postJson('/api/pastagem/movimentos/previa', [
            'fazenda_id' => $this->fazenda,
            'data' => '2026-12-05',
            'chave_idempotencia' => 'previa-http-1',
            'selecao' => ['tipo' => 'lote', 'lote_id' => $lote],
            'destinos' => [['piquete_id' => $piquete->id]],
        ]);

        $resposta->assertStatus(200);
        $resposta->assertJsonStructure([
            'selecao' => ['quantidade', 'cabecas_adultas'],
            'destinos' => [['piquete_id', 'nome', 'animal_ids', 'quantidade', 'descanso', 'dias_vazio', 'prazo_descanso', 'cabecas_adultas_depois', 'capacidade_hoje', 'acima', 'situacao_manual']],
            'ficam',
        ]);
        $resposta->assertJsonPath('selecao.quantidade', 2);
        $this->assertDatabaseCount('movimentos_pastagem', 0);
    }

    public function test_listar_piquetes_via_http(): void
    {
        Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 1', 'dias_descanso' => 30]);

        $resposta = $this->auth()->getJson("/api/piquetes?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $this->assertCount(1, $resposta->json('piquetes'));
    }

    public function test_registrar_incendio_via_http(): void
    {
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 1', 'dias_descanso' => 30]);

        $resposta = $this->auth()->postJson('/api/incendios', [
            'fazenda_id' => $this->fazenda,
            'piquete_id' => $piquete->id,
            'data_incendio' => '2026-09-30 08:00:00',
            'chave_idempotencia' => 'incendio-http-1',
        ]);

        $resposta->assertStatus(201);
    }

    public function test_listar_movimentos_via_http_isola_por_fazenda(): void
    {
        $outraFazenda = Fazenda::create(['nome' => 'Outra Fazenda'])->id;

        $this->auth()->getJson("/api/pastagem/movimentos?fazenda_id={$outraFazenda}")->assertStatus(422);
    }

    public function test_listar_movimentos_via_http(): void
    {
        $resposta = $this->auth()->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}");

        $resposta->assertStatus(200);
        $this->assertSame([], $resposta->json('movimentos'));
    }

    public function test_as_rotas_da_troca_de_piquete_nao_existem_mais(): void
    {
        $this->auth()->getJson("/api/trocas-piquete?fazenda_id={$this->fazenda}")->assertStatus(404);
        $this->auth()->postJson('/api/trocas-piquete', ['fazenda_id' => $this->fazenda])->assertStatus(404);
    }

    public function test_mover_sem_token_retorna_401(): void
    {
        $this->postJson('/api/pastagem/movimentos', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/pastagem/movimentos/previa', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->postJson('/api/pastagem/movimentos/1/desfazer', ['fazenda_id' => $this->fazenda])->assertStatus(401);
        $this->getJson("/api/pastagem/movimentos?fazenda_id={$this->fazenda}")->assertStatus(401);
    }
}
