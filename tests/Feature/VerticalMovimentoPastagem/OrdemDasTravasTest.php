<?php

namespace Tests\Feature\VerticalMovimentoPastagem;

use App\Services\LoteService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\PiqueteService;
use App\Services\Travas;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\PreparaMovimento;
use Tests\Feature\VerticalMovimentoPastagem\Concerns\TravasQueAnotam;
use Tests\TestCase;

/**
 * DAp15 (PG16a): a forma e a ordem das travas. Lote, animais, movimento e
 * piquetes, nessa ordem, cada um numa consulta só; nenhuma leitura comum antes
 * da última trava (a foto do REPEATABLE READ nasce depois de todas). O deadlock
 * em si se prova no MySQL (PG16); aqui a ordem fica fixada pelo SQL.
 */
class OrdemDasTravasTest extends TestCase
{
    use PreparaMovimento;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function espiar(): TravasQueAnotam
    {
        $espia = new TravasQueAnotam;
        $this->app->instance(Travas::class, $espia);
        // A lista recomeça no início de cada transação: só o que vem de dentro dela conta.
        Event::listen(TransactionBeginning::class, function () use ($espia) {
            $espia->lista = [];
        });
        DB::listen(function ($consulta) use ($espia) {
            if (! $espia->dentro) {
                $espia->lista[] = strtolower($consulta->sql);
            }
        });

        return $espia;
    }

    /** @return array<int, string> "trava:<método>", "leitura", "grava:lote_id" ou "grava", na ordem */
    private function marcas(TravasQueAnotam $espia): array
    {
        $marcas = [];
        foreach ($espia->lista as $item) {
            if ($item === 'fim') {
                continue;
            }
            $marcas[] = match (true) {
                str_starts_with($item, 'trava:') => $item,
                str_starts_with($item, 'select') => 'leitura',
                str_starts_with($item, 'update "animais" set "lote_id"') => 'grava:lote_id',
                default => 'grava',
            };
        }

        return $marcas;
    }

    /** As travas esperadas, na ordem, e nenhuma depois da primeira leitura comum. */
    private function assertOrdem(TravasQueAnotam $espia, array $travasEsperadas): array
    {
        $marcas = $this->marcas($espia);
        $this->assertNotEmpty($marcas, 'a transação rodou');

        $travas = array_values(array_filter($marcas, fn ($m) => str_starts_with($m, 'trava:')));
        $this->assertSame($travasEsperadas, $travas, 'as travas, na ordem: '.implode(' > ', $marcas));

        $primeiraLeitura = array_search('leitura', $marcas, true);
        if ($primeiraLeitura !== false) {
            $this->assertSame([], array_values(array_filter(array_slice($marcas, $primeiraLeitura), fn ($m) => str_starts_with($m, 'trava:'))),
                'nenhuma trava depois da primeira leitura comum: '.implode(' > ', $marcas));
        }

        return $marcas;
    }

    private function servico(): MovimentoPastagemService
    {
        return app(MovimentoPastagemService::class);
    }

    private function corpoDoMover(array $selecao, array $destinos, string $chave): array
    {
        return ['data' => '2026-12-05', 'chave_idempotencia' => $chave, 'selecao' => $selecao, 'destinos' => $destinos];
    }

    // ---- o mover ------------------------------------------------------------------

    public function test_mover_por_animais_trava_animais_e_depois_piquetes(): void
    {
        $ids = $this->animais(3);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete([$ids[0]], $grota);
        $espia = $this->espiar();

        $this->servico()->mover($this->dono, $this->fazenda, $this->corpoDoMover(
            $this->selecaoAnimais($ids), [['piquete_id' => $acude]], 'ordem-animais'));

        $this->assertOrdem($espia, ['trava:animais', 'trava:piquetes']);
        $this->assertSame($acude, $this->piqueteDe($ids[0]));
    }

    public function test_mover_por_lote_com_de_piquete_trava_lote_ids_do_lote_animais_e_piquetes(): void
    {
        [$lote, $ids] = $this->loteCom(3);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete($ids, $acude);
        $espia = $this->espiar();

        $this->servico()->mover($this->dono, $this->fazenda, $this->corpoDoMover(
            $this->selecaoLote($lote, $acude), [['piquete_id' => $grota]], 'ordem-lote'));

        $this->assertOrdem($espia, ['trava:lote', 'trava:idsDoLote', 'trava:animais', 'trava:piquetes']);
        $this->assertSame($grota, $this->piqueteDe($ids[2]));
    }

    public function test_mover_recusado_na_conferencia_tambem_so_le_depois_das_travas(): void
    {
        $ids = $this->animais(2);
        $acude = $this->piquete('Açude', 30);
        $this->noPiquete($ids, $acude);
        $espia = $this->espiar();

        $r = $this->mover($this->selecaoAnimais($ids), [['piquete_id' => $acude]], null, 'ordem-recusa');

        $this->assertRecusa($r, 'Esses animais já estão no piquete Açude.');
        $this->assertOrdem($espia, ['trava:animais', 'trava:piquetes']);
    }

    // ---- o desfazer ---------------------------------------------------------------

    public function test_desfazer_com_destino_reaberto_trava_animais_movimento_e_piquetes_numa_vez(): void
    {
        $ids = $this->animais(2);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete($ids, $grota);
        $this->situacaoAMao($acude, 'queimado', '2026-12-01');
        $movimento = (int) $this->mover($this->selecaoAnimais($ids), [['piquete_id' => $acude]], null, 'ordem-reabre', ['reabrir' => [$acude]])
            ->assertCreated()->json('movimento.id');
        $this->assertCount(1, $this->historicoDoPiquete($acude, 'reaberto'));
        $espia = $this->espiar();

        $this->servico()->desfazer($this->dono, $this->fazenda, $movimento, 'ordem-desfaz');

        $this->assertOrdem($espia, ['trava:animais', 'trava:movimento', 'trava:piquetes']);
        $this->assertSame('queimado', DB::table('piquetes')->where('id', $acude)->value('situacao_manual'), 'o devolverSituacoes usou os piquetes travados');
        $this->assertSame($grota, $this->piqueteDe($ids[0]));
    }

    // ---- o colocar e o tirar --------------------------------------------------------

    public function test_colocar_com_levar_trava_lote_animais_grava_o_lote_e_so_entao_os_piquetes(): void
    {
        [$lote, $doLote] = $this->loteCom(2);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $this->noPiquete($doLote, $acude);
        $livres = $this->animais(2);
        $this->noPiquete([$livres[0]], $grota);
        $espia = $this->espiar();

        app(LoteService::class)->colocar($this->dono, $this->fazenda, $lote, $livres, 'ordem-colocar', $acude);

        $marcas = $this->assertOrdem($espia, ['trava:lote', 'trava:animais', 'trava:piquetes']);
        $animais = array_search('trava:animais', $marcas, true);
        $grava = array_search('grava:lote_id', $marcas, true);
        $piquetes = array_search('trava:piquetes', $marcas, true);
        $this->assertNotFalse($grava, 'o lote_id foi gravado');
        $this->assertTrue($animais < $grava && $grava < $piquetes, 'o lote_id vem antes dos piquetes (M5b): '.implode(' > ', $marcas));
        $this->assertSame($acude, $this->piqueteDe($livres[0]));
        $this->assertSame(1, $this->totalDeMovimentos());
    }

    public function test_colocar_sem_levar_trava_lote_e_animais_e_depois_grava(): void
    {
        [$lote] = $this->loteCom(1);
        $livres = $this->animais(2);
        $espia = $this->espiar();

        app(LoteService::class)->colocar($this->dono, $this->fazenda, $lote, $livres, 'ordem-colocar-seco');

        $marcas = $this->assertOrdem($espia, ['trava:lote', 'trava:animais']);
        $this->assertSame(['trava:lote', 'trava:animais', 'grava:lote_id'], array_slice($marcas, 0, 3));
    }

    public function test_tirar_trava_lote_e_animais_e_depois_grava(): void
    {
        [$lote, $ids] = $this->loteCom(3);
        $espia = $this->espiar();

        app(LoteService::class)->tirar($this->dono, $this->fazenda, $lote, [$ids[0]], 'ordem-tirar');

        $marcas = $this->assertOrdem($espia, ['trava:lote', 'trava:animais']);
        $this->assertSame(['trava:lote', 'trava:animais', 'grava:lote_id'], array_slice($marcas, 0, 3));
    }

    public function test_desfazer_o_lote_trava_o_lote_e_os_ids_do_lote(): void
    {
        [$lote] = $this->loteCom(2);
        $espia = $this->espiar();

        app(LoteService::class)->desfazer($this->dono, $this->fazenda, $lote, 'ordem-desfaz-lote');

        $this->assertOrdem($espia, ['trava:lote', 'trava:idsDoLote']);
    }

    // ---- o arquivar -----------------------------------------------------------------

    public function test_arquivar_trava_so_o_piquete_e_conta_fora_de_trava(): void
    {
        $acude = $this->piquete('Açude', 30);
        $espia = $this->espiar();

        app(PiqueteService::class)->arquivar($this->dono, $this->fazenda, $acude, 'ordem-arquivar');

        $marcas = $this->assertOrdem($espia, ['trava:piquetes']);
        $this->assertSame('trava:piquetes', $marcas[0]);
        $this->assertSame('leitura', $marcas[1], 'a contagem dos ativos é leitura comum');
    }

    // ---- o SQL de cada método da ajuda ----------------------------------------------

    /** @return array<int, string> o SQL de cada consulta que $acao fez, dentro de uma transação */
    private function sqlDe(callable $acao): array
    {
        $sql = [];
        DB::listen(function ($consulta) use (&$sql) {
            $sql[] = $consulta->sql;
        });
        DB::transaction($acao);

        return $sql;
    }

    public function test_o_sql_de_cada_trava_da_ajuda(): void
    {
        [$lote, $ids] = $this->loteCom(2);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $movimento = $this->moverLoteEm($lote, $acude, '2026-12-01');
        $travas = new Travas;

        $this->assertSame(['select * from "lotes" where "fazenda_id" = ? and "id" = ? limit 1'],
            $this->sqlDe(fn () => $travas->lote($this->fazenda, $lote)));
        $this->assertSame(['select "id" from "animais" where "lote_id" = ? order by "id" asc'],
            $this->sqlDe(fn () => $travas->idsDoLote($lote)));
        $this->assertSame(['select * from "animais" where "id" in (?, ?) order by "id" asc'],
            $this->sqlDe(fn () => $travas->animais([$ids[1], $ids[0]])));
        $this->assertSame(['select * from "piquetes" where "id" in (?, ?) order by "id" asc'],
            $this->sqlDe(fn () => $travas->piquetes([$grota, $acude])));
        $this->assertSame(['select * from "movimentos_pastagem" where "id" = ? limit 1'],
            $this->sqlDe(fn () => $travas->movimento($movimento)));
    }

    public function test_a_ajuda_devolve_o_que_leu_pela_chave_e_em_ordem(): void
    {
        [$lote, $ids] = $this->loteCom(2);
        $acude = $this->piquete('Açude', 30);
        $grota = $this->piquete('Grota', 30);
        $travas = new Travas;

        DB::transaction(function () use ($travas, $lote, $ids, $acude, $grota) {
            $this->assertSame($lote, $travas->lote($this->fazenda, $lote)->id);
            $this->assertNull($travas->lote($this->fazenda + 99, $lote), 'de outra fazenda não vem');
            $this->assertSame([$ids[0], $ids[1]], $travas->idsDoLote($lote));
            $this->assertSame([$ids[0], $ids[1]], $travas->animais([$ids[1], $ids[0], $ids[1]])->pluck('id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame([$acude, $grota], $travas->piquetes([$grota, $acude, $grota])->keys()->all());
            $this->assertNull($travas->movimento(999999));
        });
    }
}
