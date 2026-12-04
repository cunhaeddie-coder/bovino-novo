<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAp7 (PG04): as recusas do movimento, a idempotência e o isolamento por
 * fazenda. Toda recusa é 422 com `mensagem`, sem efeito nenhum.
 */
class RecusasDoMovimentoTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function nadaMudou(array $ids): void
    {
        $this->assertSame(0, $this->totalDeMovimentos());
        $this->assertSame(0, DB::table('movimento_pastagem_animais')->count());
        $this->assertSame(0, $this->eventos('animais_movidos'));
        foreach ($ids as $id) {
            $this->assertNull($this->piqueteDe($id));
        }
    }

    public function test_sem_nenhum_animal_na_selecao_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete($ids, $grota);

        // O lote não tem ninguém "sem piquete".
        $this->assertRecusa(
            $this->mover($this->selecaoLote($lote, null, true), [['piquete_id' => $acude]]),
            'Escolha os animais.'
        );
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_destino_arquivado_e_recusado(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $velho = $this->piquete('Pasto Arquivado', 30);
        DB::table('piquetes')->where('id', $velho)->update(['arquivado_em' => now()]);

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $velho]])->assertStatus(422);

        $this->nadaMudou($ids);
    }

    public function test_destino_com_situacao_a_mao_exige_reabrir(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $brejo = $this->piquete('Brejo', 30);
        DB::table('piquetes')->where('id', $brejo)->update(['situacao_manual' => 'vedado', 'situacao_manual_desde' => '2026-03-10']);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $brejo]]);

        $this->assertRecusa($r, 'O Brejo está vedado. Confirme para abrir.');
        $this->nadaMudou($ids);
        $this->assertSame('vedado', DB::table('piquetes')->where('id', $brejo)->value('situacao_manual'));
    }

    public function test_reabrir_limpa_a_situacao_a_mao_e_grava_a_linha_reaberto(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $baixada = $this->piquete('Baixada', 30);
        DB::table('piquetes')->where('id', $baixada)->update(['situacao_manual' => 'reforma', 'situacao_manual_desde' => '2026-11-10']);

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $baixada]], null, null, ['reabrir' => [$baixada]])->assertCreated();

        $piquete = DB::table('piquetes')->where('id', $baixada)->first();
        $this->assertNull($piquete->situacao_manual);
        $this->assertNull($piquete->situacao_manual_desde);
        $linha = DB::table('piquete_historico')->where('piquete_id', $baixada)->where('tipo', 'reaberto')->first();
        $this->assertNotNull($linha);
        $this->assertSame($this->dono, (int) $linha->usuario_id);
        $this->assertSame($baixada, $this->piqueteDe($ids[0]));
    }

    public function test_quantidade_maior_que_a_do_lote_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(5, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 7], ['piquete_id' => $grota]]);

        $this->assertRecusa($r, 'Só há 5');
        $this->nadaMudou($ids);
    }

    public function test_animais_que_ja_estao_no_destino_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($ids, $acude);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]]);

        $this->assertRecusa($r, 'Esses animais já estão no Açude.');
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_destino_repetido_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude, 'quantidade' => 2], ['piquete_id' => $acude]]);

        $r->assertStatus(422);
        $this->nadaMudou($ids);
    }

    public function test_data_no_futuro_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $r = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], '2026-12-06');

        $r->assertStatus(422);
        $this->nadaMudou($ids);
    }

    public function test_data_antes_do_ultimo_movimento_do_animal_recusa_com_a_data_e_o_numero(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->moverLoteEm($lote, $acude, '2026-12-03');

        $r = $this->mover($this->selecaoAnimais([$ids[1]]), [['piquete_id' => $grota]], '2026-12-01');

        $this->assertRecusa($r, "nº {$ids[1]}");
        $this->assertRecusa($r, 'foi movido em 03/12/2026. A data não pode ser antes disso.');
        $this->assertSame($acude, $this->piqueteDe($ids[1]));
        $this->assertSame(1, $this->totalDeMovimentos());
    }

    public function test_data_igual_a_do_ultimo_movimento_vale(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->moverLoteEm($lote, $acude, '2026-12-03');

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $grota]], '2026-12-03')->assertCreated();

        $this->assertSame($grota, $this->piqueteDe($ids[0]));
    }

    public function test_movimento_desfeito_nao_trava_a_data(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-03');
        $this->desfazer($movimento, 'desfaz-1')->assertOk();

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $grota]], '2026-12-01')->assertCreated();

        $this->assertSame($grota, $this->piqueteDe($ids[0]));
    }

    public function test_animal_vendido_na_selecao_recusa_e_nao_move_os_outros(): void
    {
        $ids = $this->animais(3, ['categoria' => 'jovem']);
        $acude = $this->piquete('Açude', 30);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[1]], 2600.00, '2026-12-02 09:00:00', 'venda-do-22');

        $r = $this->mover($this->selecaoAnimais($ids), [['piquete_id' => $acude]]);

        $this->assertRecusa($r, "nº {$ids[1]}");
        $this->assertRecusa($r, 'não está mais no rebanho');
        $this->nadaMudou($ids);
    }

    public function test_animal_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        $meu = $this->animal();
        $deles = $this->animal([], $outraFazenda);
        $acude = $this->piquete('Açude', 30);

        $r = $this->mover($this->selecaoAnimais([$meu, $deles]), [['piquete_id' => $acude]]);

        $r->assertStatus(422);
        $this->nadaMudou([$meu]);
        $this->assertNull($this->piqueteDe($deles));
    }

    public function test_lote_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$loteDeles, $ids] = $this->loteCom(2, 'Lote deles', [], $outraFazenda);
        $acude = $this->piquete('Açude', 30);

        $this->mover($this->selecaoLote($loteDeles), [['piquete_id' => $acude]])->assertStatus(422);

        $this->assertNull($this->piqueteDe($ids[0]));
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_piquete_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $piqueteDeles = $this->piquete('Açude', 30, $outraFazenda);

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $piqueteDeles]])->assertStatus(422);

        $this->nadaMudou($ids);
    }

    public function test_usuario_sem_relacao_com_a_fazenda_nao_move(): void
    {
        [, , $tokenDeles] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], null, null, [], $tokenDeles)->assertStatus(422);

        $this->nadaMudou($ids);
    }

    public function test_chave_vazia_recusa(): void
    {
        [$lote, $ids] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);

        $r = $this->como($this->token)->postJson('/api/pastagem/movimentos', $this->corpo($this->selecaoLote($lote), [['piquete_id' => $acude]], null, '   '));

        $r->assertStatus(422);
        $this->nadaMudou($ids);
    }

    public function test_a_mesma_chave_nao_move_de_novo_e_devolve_o_movimento_da_primeira_vez(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);

        $primeira = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], null, 'chave-repetida')->assertCreated();
        // Reenvio com o corpo igual: a resposta é a da primeira vez.
        $segunda = $this->mover($this->selecaoLote($lote), [['piquete_id' => $acude]], null, 'chave-repetida')->assertOk();

        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($primeira->json('movimento.id'), $segunda->json('movimento.id'));
        $this->assertSame(1, $this->totalDeMovimentos());
        $this->assertSame(4, DB::table('movimento_pastagem_animais')->count());
        $this->assertSame(1, $this->eventos('animais_movidos'));
        $this->assertSame($acude, $this->piqueteDe($ids[0]));

        // Mesma chave com outro destino: continua sem efeito, devolve o primeiro.
        $terceira = $this->mover($this->selecaoLote($lote), [['piquete_id' => $grota]], null, 'chave-repetida')->assertOk();
        $this->assertSame($primeira->json('movimento.id'), $terceira->json('movimento.id'));
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
    }

    public function test_a_mesma_chave_em_outra_fazenda_nao_e_reenvio(): void
    {
        [$outraFazenda, , $tokenDeles] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote] = $this->loteCom(2, 'Garrotes');
        [$loteDeles] = $this->loteCom(2, 'Garrotes deles', [], $outraFazenda);
        $meuPiquete = $this->piquete('Açude', 30);
        $piqueteDeles = $this->piquete('Açude', 30, $outraFazenda);

        $meu = $this->mover($this->selecaoLote($lote), [['piquete_id' => $meuPiquete]], null, 'chave-comum')->assertCreated();
        $deles = $this->mover($this->selecaoLote($loteDeles), [['piquete_id' => $piqueteDeles]], null, 'chave-comum', [], $tokenDeles, $outraFazenda)->assertCreated();

        $deles->assertJsonPath('reenvio_detectado', false);
        $this->assertNotSame($meu->json('movimento.id'), $deles->json('movimento.id'));
        $this->assertSame(2, $this->totalDeMovimentos());
    }
}
