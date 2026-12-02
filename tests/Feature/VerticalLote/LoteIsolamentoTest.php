<?php

namespace Tests\Feature\VerticalLote;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * E4: o lote de uma fazenda não atravessa a fronteira de outra (INV-029). Quem
 * pede um lote que é de outra fazenda recebe "não encontrado", em toda leitura
 * e em toda ação, e nada muda no lote nem nos animais dele.
 */
class LoteIsolamentoTest extends TestCase
{
    use PreparaLote;
    use RefreshDatabase;

    private int $fazendaA;

    private int $fazendaB;

    private string $tokenA;

    private string $tokenB;

    private int $loteDeB;

    /** @var int[] */
    private array $animaisDeB;

    private int $animalDeA;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazendaA, , $this->tokenA] = $this->fazendaComDono('Sítio Primavera', 'ana@x.com');
        [$this->fazendaB, , $this->tokenB] = $this->fazendaComDono('Fazenda Serra Azul', 'beto@x.com');
        [$this->loteDeB, $this->animaisDeB] = $this->loteComAnimais($this->fazendaB, [1850.00, 3420.00], 'Lote do Beto');
        $this->animalDeA = $this->animalSemLote($this->fazendaA, 2710.00)->id;
    }

    private function assertNaoEncontrado($resposta): void
    {
        $resposta->assertStatus(422);
        $this->assertStringContainsString('não encontrado', mb_strtolower((string) $resposta->json('mensagem')));
    }

    public function test_leitura_do_lote_de_outra_fazenda_e_nao_encontrado(): void
    {
        $this->assertNaoEncontrado($this->como($this->tokenA)->getJson("/api/lotes/{$this->loteDeB}?fazenda_id={$this->fazendaA}"));
    }

    public function test_leitura_do_lote_apontando_a_fazenda_de_outro_usuario_e_recusada(): void
    {
        $this->como($this->tokenA)->getJson("/api/lotes/{$this->loteDeB}?fazenda_id={$this->fazendaB}")->assertStatus(422);
        $this->como($this->tokenA)->getJson("/api/lotes?fazenda_id={$this->fazendaB}")->assertStatus(422);
    }

    public function test_lista_so_traz_os_lotes_da_propria_fazenda(): void
    {
        $this->como($this->tokenA)->postJson('/api/lotes', [
            'fazenda_id' => $this->fazendaA, 'nome' => 'Lote da Ana', 'animal_ids' => [$this->animalDeA], 'chave_idempotencia' => 'criar-a',
        ])->assertCreated();

        $r = $this->como($this->tokenA)->getJson("/api/lotes?fazenda_id={$this->fazendaA}&incluir_desfeitos=1")->assertOk();

        $this->assertSame(['Lote da Ana'], array_column($r->json('lotes'), 'nome'));
    }

    public function test_colocar_tirar_e_desfazer_em_lote_de_outra_fazenda_sao_nao_encontrado_e_sem_efeito(): void
    {
        $this->assertNaoEncontrado($this->como($this->tokenA)->postJson("/api/lotes/{$this->loteDeB}/colocar", [
            'fazenda_id' => $this->fazendaA, 'animal_ids' => [$this->animalDeA], 'chave_idempotencia' => 'x1',
        ]));
        $this->assertNaoEncontrado($this->como($this->tokenA)->postJson("/api/lotes/{$this->loteDeB}/tirar", [
            'fazenda_id' => $this->fazendaA, 'animal_ids' => [$this->animaisDeB[0]], 'chave_idempotencia' => 'x2',
        ]));
        $this->assertNaoEncontrado($this->como($this->tokenA)->postJson("/api/lotes/{$this->loteDeB}/desfazer", [
            'fazenda_id' => $this->fazendaA, 'chave_idempotencia' => 'x3',
        ]));

        $this->assertNull(DB::table('lotes')->where('id', $this->loteDeB)->value('desfeito_em'));
        $this->assertSame(2, $this->qtdDoLote($this->loteDeB));
        $this->assertNull(DB::table('animais')->where('id', $this->animalDeA)->value('lote_id'));
        $this->assertSame(0, DB::table('lote_historico')->count());
    }

    public function test_criar_com_animal_de_outra_fazenda_e_recusado_sem_efeito(): void
    {
        $r = $this->como($this->tokenA)->postJson('/api/lotes', [
            'fazenda_id' => $this->fazendaA, 'nome' => 'Roubo', 'animal_ids' => [$this->animalDeA, $this->animaisDeB[0]], 'chave_idempotencia' => 'criar-ruim',
        ]);

        $r->assertStatus(422);
        $this->assertSame(0, DB::table('lotes')->where('fazenda_id', $this->fazendaA)->count());
        $this->assertSame($this->loteDeB, (int) DB::table('animais')->where('id', $this->animaisDeB[0])->value('lote_id'));
        $this->assertNull(DB::table('animais')->where('id', $this->animalDeA)->value('lote_id'));
    }

    public function test_mesma_chave_em_fazendas_diferentes_cria_dois_lotes(): void
    {
        $animalDeB = $this->animalSemLote($this->fazendaB, 1200.00)->id;

        $a = $this->como($this->tokenA)->postJson('/api/lotes', ['fazenda_id' => $this->fazendaA, 'nome' => 'Lote', 'animal_ids' => [$this->animalDeA], 'chave_idempotencia' => 'igual'])->assertCreated();
        $b = $this->como($this->tokenB)->postJson('/api/lotes', ['fazenda_id' => $this->fazendaB, 'nome' => 'Lote', 'animal_ids' => [$animalDeB], 'chave_idempotencia' => 'igual'])->assertCreated();

        $a->assertJsonPath('reenvio_detectado', false);
        $b->assertJsonPath('reenvio_detectado', false);
        $this->assertNotSame($a->json('lote.id'), $b->json('lote.id'));
    }

    public function test_lista_de_animais_nao_mostra_o_nome_do_lote_de_outra_fazenda(): void
    {
        $r = $this->como($this->tokenA)->getJson("/api/animais?fazenda_id={$this->fazendaA}")->assertOk();

        $this->assertStringNotContainsString('Lote do Beto', $r->getContent());
    }
}
