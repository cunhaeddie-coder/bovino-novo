<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\TestCase;

/**
 * DAp7 (PG04): o lote com os piquetes dele e o "colocar" com
 * `levar_para_piquete_id`, na mesma transação do movimento. Tirar animais e
 * desfazer o lote não mexem no pasto de ninguém. Hoje é 05/12/2026.
 */
class MovimentoNoLoteTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function colocar(int $lote, array $ids, array $extra = [], string $chave = 'colocar-1')
    {
        return $this->como($this->token)->postJson("/api/lotes/{$lote}/colocar", array_merge([
            'fazenda_id' => $this->fazenda, 'animal_ids' => $ids, 'chave_idempotencia' => $chave,
        ], $extra));
    }

    /** @return array<int,array{piquete_id:int,nome:string,quantidade:int}> por piquete_id */
    private function piquetesDoLote(array $lote): array
    {
        $porPiquete = [];
        foreach ($lote['piquetes'] as $p) {
            $porPiquete[(int) $p['piquete_id']] = $p;
        }

        return $porPiquete;
    }

    // ---- o lote com os piquetes --------------------------------------------------

    public function test_o_lote_aberto_mostra_onde_esta_cada_parte(): void
    {
        [$lote, $ids] = $this->loteCom(6, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete([$ids[0], $ids[1], $ids[2]], $acude);
        $this->noPiquete([$ids[3]], $grota);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$ids[2]], 2900.00, '2026-12-02 09:00:00', 'venda-1');

        $r = $this->como($this->token)->getJson("/api/lotes/{$lote}?fazenda_id={$this->fazenda}")->assertOk();

        $porPiquete = $this->piquetesDoLote($r->json('lote'));
        $this->assertCount(2, $porPiquete);
        $this->assertSame(2, $porPiquete[$acude]['quantidade'], 'o vendido não conta');
        $this->assertSame('Açude', $porPiquete[$acude]['nome']);
        $this->assertSame(1, $porPiquete[$grota]['quantidade']);
        $this->assertSame(2, $r->json('lote.sem_piquete'));
    }

    public function test_a_lista_dos_lotes_traz_os_piquetes_de_cada_um(): void
    {
        [$doAcude, $idsA] = $this->loteCom(3, 'Lote do Açude');
        [$semPasto] = $this->loteCom(4, 'Lote sem pasto');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($idsA, $acude);

        $r = $this->como($this->token)->getJson("/api/lotes?fazenda_id={$this->fazenda}")->assertOk();

        $porLote = [];
        foreach ($r->json('lotes') as $l) {
            $porLote[(int) $l['id']] = $l;
        }
        $this->assertSame(3, $this->piquetesDoLote($porLote[$doAcude])[$acude]['quantidade']);
        $this->assertSame(0, $porLote[$doAcude]['sem_piquete']);
        $this->assertSame([], $porLote[$semPasto]['piquetes']);
        $this->assertSame(4, $porLote[$semPasto]['sem_piquete']);
    }

    // ---- colocar com "levar" -------------------------------------------------------

    public function test_colocar_levando_para_o_piquete_poe_no_lote_e_move_na_mesma_transacao(): void
    {
        [$lote, $doLote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($doLote, $acude);
        $livres = $this->animais(3, ['categoria' => 'jovem']);

        $this->colocar($lote, $livres, ['levar_para_piquete_id' => $acude])->assertOk();

        foreach ($livres as $id) {
            $this->assertSame($lote, (int) DB::table('animais')->where('id', $id)->value('lote_id'));
            $this->assertSame($acude, $this->piqueteDe($id));
        }
        $this->assertSame(1, $this->totalDeMovimentos());
        $movimento = DB::table('movimentos_pastagem')->first();
        $this->assertSame($this->dono, (int) $movimento->usuario_id);
        $this->assertSame('2026-12-05', $this->dia($movimento->data));
        $this->assertSame([$livres[0] => null, $livres[1] => null, $livres[2] => null], $this->origensDo((int) $movimento->id));
        $this->assertSame($livres, $this->animaisLevadosPara((int) $movimento->id, $acude));
        $this->assertSame(1, $this->eventos('animais_movidos'));
        $this->assertSame(1, DB::table('lote_historico')->where('lote_id', $lote)->where('tipo', 'colocados')->count());
    }

    public function test_colocar_sem_levar_nao_mexe_no_piquete(): void
    {
        [$lote, $doLote] = $this->loteCom(2, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($doLote, $acude);
        $livres = $this->animais(2);

        $this->colocar($lote, $livres, ['levar_para_piquete_id' => null])->assertOk();

        $this->assertSame($lote, (int) DB::table('animais')->where('id', $livres[0])->value('lote_id'));
        $this->assertNull($this->piqueteDe($livres[0]));
        $this->assertNull($this->piqueteDe($livres[1]));
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_colocar_recusado_nao_move_ninguem(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        [, $deOutroLote] = $this->loteCom(1, 'Outro lote');
        $acude = $this->piquete('Açude', 30);
        $livres = $this->animais(2);

        // Um dos três já é de outro lote: o colocar todo é recusado.
        $this->colocar($lote, [$livres[0], $livres[1], $deOutroLote[0]], ['levar_para_piquete_id' => $acude])->assertStatus(422);

        $this->assertSame(0, $this->totalDeMovimentos());
        $this->assertNull($this->piqueteDe($livres[0]));
        $this->assertNull($this->piqueteDe($livres[1]));
        $this->assertNull(DB::table('animais')->where('id', $livres[0])->value('lote_id'));
        $this->assertSame(0, $this->eventos('animais_movidos'));
    }

    public function test_levar_para_piquete_recusado_desfaz_tambem_o_colocar(): void
    {
        [$lote] = $this->loteCom(2, 'Garrotes');
        $arquivado = $this->piquete('Pasto Arquivado', 30);
        DB::table('piquetes')->where('id', $arquivado)->update(['arquivado_em' => now()]);
        $livres = $this->animais(2);

        $this->colocar($lote, $livres, ['levar_para_piquete_id' => $arquivado])->assertStatus(422);

        $this->assertNull(DB::table('animais')->where('id', $livres[0])->value('lote_id'), 'o colocar não aconteceu');
        $this->assertSame(0, DB::table('lote_historico')->where('lote_id', $lote)->where('tipo', 'colocados')->count());
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_levar_para_piquete_de_outra_fazenda_recusa(): void
    {
        [$outraFazenda] = $this->fazendaComDono('Fazenda Vizinha', 'ines@vizinha.com');
        [$lote] = $this->loteCom(2, 'Garrotes');
        $piqueteDeles = $this->piquete('Açude', 30, $outraFazenda);
        $livres = $this->animais(2);

        $this->colocar($lote, $livres, ['levar_para_piquete_id' => $piqueteDeles])->assertStatus(422);

        $this->assertNull(DB::table('animais')->where('id', $livres[0])->value('lote_id'));
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    // ---- tirar e desfazer o lote -----------------------------------------------------

    public function test_tirar_animais_do_lote_nao_muda_o_piquete(): void
    {
        [$lote, $ids] = $this->loteCom(4, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($ids, $acude);

        $this->como($this->token)->postJson("/api/lotes/{$lote}/tirar", [
            'fazenda_id' => $this->fazenda, 'animal_ids' => [$ids[0], $ids[1]], 'chave_idempotencia' => 'tirar-1',
        ])->assertOk();

        $this->assertNull(DB::table('animais')->where('id', $ids[0])->value('lote_id'));
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertSame($acude, $this->piqueteDe($ids[1]));
        $this->assertSame(0, $this->totalDeMovimentos());
    }

    public function test_desfazer_o_lote_nao_muda_o_piquete(): void
    {
        [$lote, $ids] = $this->loteCom(3, 'Garrotes');
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete([$ids[0], $ids[1]], $acude);
        $this->noPiquete([$ids[2]], $grota);

        $this->como($this->token)->postJson("/api/lotes/{$lote}/desfazer", [
            'fazenda_id' => $this->fazenda, 'chave_idempotencia' => 'desfazer-lote-1',
        ])->assertOk();

        $this->assertSame($acude, $this->piqueteDe($ids[0]));
        $this->assertSame($grota, $this->piqueteDe($ids[2]));
        $this->assertSame(0, $this->totalDeMovimentos());
    }
}
