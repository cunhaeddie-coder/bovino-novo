<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Piquete;
use App\Services\LoteService;
use App\Services\Pastagem\MovimentoPastagemService;
use App\Services\VendaService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CongelaNaNoiteDeBrasilia;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;
use Tests\TestCase;

/**
 * E4, DA10: o LoteService (criar, colocar, tirar, desfazer). Assinaturas
 * propostas pelos testes, no estilo dos outros Services:
 *   criar(usuario, fazenda, nome, animalIds, chave)
 *   colocar|tirar(usuario, fazenda, loteId, animalIds, chave)
 *   desfazer(usuario, fazenda, loteId, chave)
 * todas devolvendo ['reenvio_detectado' => bool, 'lote' => Lote].
 */
class LoteDominioTest extends TestCase
{
    use CongelaNaNoiteDeBrasilia;
    use PreparaLote;
    use RefreshDatabase;

    private LoteService $lotes;

    private int $fazenda;

    private int $dono;

    /** @var int[] animais ativos, sem lote, custos 1850, 3420, 2710, 990 */
    private array $animais;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lotes = app(LoteService::class);
        [$this->fazenda, $this->dono] = $this->fazendaComDono('Sítio Primavera', 'ana@x.com');
        $this->animais = array_map(fn (float $c) => $this->animalSemLote($this->fazenda, $c)->id, [1850.00, 3420.00, 2710.00, 990.00]);
    }

    private function historico(int $lote): array
    {
        return DB::table('lote_historico')->where('lote_id', $lote)->orderBy('id')->get()
            ->map(fn ($h) => ['tipo' => $h->tipo, 'animal_ids' => json_decode($h->animal_ids, true), 'usuario_id' => (int) $h->usuario_id])
            ->all();
    }

    private function loteDe(int $animal): ?int
    {
        $lote = DB::table('animais')->where('id', $animal)->value('lote_id');

        return $lote === null ? null : (int) $lote;
    }

    private function criarLote(array $ids, string $nome = 'Garrotes Nelore', string $chave = 'criar-1'): int
    {
        return $this->lotes->criar($this->dono, $this->fazenda, $nome, $ids, $chave)['lote']->id;
    }

    public function test_criar_lote_com_nome_e_animais_ativos_sem_lote(): void
    {
        $r = $this->lotes->criar($this->dono, $this->fazenda, '  Garrotes Nelore — pasto do córrego ', [$this->animais[0], $this->animais[1]], 'criar-1');

        $this->assertFalse($r['reenvio_detectado']);
        $lote = $r['lote']->fresh();
        $this->assertSame($this->fazenda, $lote->fazenda_id);
        $this->assertSame('Garrotes Nelore — pasto do córrego', $lote->nome);
        $this->assertNull($lote->desfeito_em);
        $this->assertSame($lote->id, $this->loteDe($this->animais[0]));
        $this->assertSame($lote->id, $this->loteDe($this->animais[1]));
        $this->assertNull($this->loteDe($this->animais[2]));
    }

    public function test_criar_nao_muda_o_custo_de_nenhum_animal(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1]]);

        $this->assertEqualsWithDelta(1850.00, (float) Animal::find($this->animais[0])->custo_aquisicao, 0.001);
        $this->assertEqualsWithDelta(3420.00, (float) Animal::find($this->animais[1])->custo_aquisicao, 0.001);
        $this->assertEqualsWithDelta(5270.00, $this->somaDoLote($lote), 0.001);
        $this->assertSame(2, $this->qtdDoLote($lote));
    }

    public function test_criar_grava_historico_e_evento(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1]]);

        $this->assertSame([['tipo' => 'criado', 'animal_ids' => [$this->animais[0], $this->animais[1]], 'usuario_id' => $this->dono]], $this->historico($lote));
        $evento = EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'lote_criado')->sole();
        $this->assertSame($lote, (int) $evento->payload['lote_id']);
    }

    public function test_criar_recusa_nome_vazio_nome_grande_e_lote_sem_animal(): void
    {
        foreach ([['   ', [$this->animais[0]]], [str_repeat('a', 81), [$this->animais[0]]], ['Lote', []]] as $i => [$nome, $ids]) {
            try {
                $this->lotes->criar($this->dono, $this->fazenda, $nome, $ids, "invalido-{$i}");
                $this->fail("caso {$i} devia ser recusado");
            } catch (DomainException) {
            }
        }

        $this->assertSame(0, DB::table('lotes')->count());
        $this->assertSame(0, DB::table('lote_historico')->count());
        $this->assertNull($this->loteDe($this->animais[0]));
    }

    public function test_criar_aceita_nome_de_80_caracteres(): void
    {
        $lote = $this->lotes->criar($this->dono, $this->fazenda, str_repeat('a', 80), [$this->animais[0]], 'oitenta')['lote'];

        $this->assertSame(80, mb_strlen($lote->fresh()->nome));
    }

    public function test_criar_recusa_animal_que_ja_esta_em_lote_sem_efeito_nenhum(): void
    {
        $primeiro = $this->criarLote([$this->animais[0]]);

        try {
            $this->criarLote([$this->animais[1], $this->animais[0]], 'Outro', 'criar-2');
            $this->fail('animal em lote devia ser recusado');
        } catch (DomainException) {
        }

        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertSame($primeiro, $this->loteDe($this->animais[0]));
        $this->assertNull($this->loteDe($this->animais[1]), 'nenhum_animal_do_pedido_mudou');
        $this->assertCount(1, $this->historico($primeiro));
        $this->assertSame(1, EventoDominio::where('tipo', 'lote_criado')->count());
    }

    public function test_criar_recusa_animal_vendido_morto_e_de_outra_fazenda_sem_efeito(): void
    {
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 3000.00, '2026-12-05 10:00:00', 'venda-1');
        [$outraFazenda] = $this->fazendaComDono('Fazenda Serra Azul', 'beto@x.com');
        $alheio = $this->animalSemLote($outraFazenda, 1200.00)->id;
        $morto = $this->animalSemLote($this->fazenda, 800.00, ['status' => 'morto'])->id;

        foreach ([$this->animais[2], $alheio, $morto] as $i => $recusado) {
            try {
                $this->criarLote([$this->animais[0], $recusado], 'Lote', "tenta-{$i}");
                $this->fail("animal {$recusado} devia ser recusado");
            } catch (DomainException) {
            }
        }

        $this->assertSame(0, DB::table('lotes')->count());
        $this->assertNull($this->loteDe($this->animais[0]));
        $this->assertNull($this->loteDe($alheio));
    }

    public function test_colocar_animais_no_lote_guarda_historico_e_evento_sem_mudar_custo(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);

        $r = $this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1], $this->animais[2]], 'colocar-1');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame($lote, $this->loteDe($this->animais[1]));
        $this->assertSame($lote, $this->loteDe($this->animais[2]));
        $this->assertSame(3, $this->qtdDoLote($lote));
        $this->assertEqualsWithDelta(7980.00, $this->somaDoLote($lote), 0.001);
        $this->assertEqualsWithDelta(3420.00, (float) Animal::find($this->animais[1])->custo_aquisicao, 0.001);
        $this->assertSame(['colocados', [$this->animais[1], $this->animais[2]]], [$this->historico($lote)[1]['tipo'], $this->historico($lote)[1]['animal_ids']]);
        $this->assertSame(1, EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'lote_animais_colocados')->count());
    }

    public function test_colocar_recusa_animal_que_ja_esta_em_outro_lote_e_mover_e_tirar_e_colocar(): void
    {
        $a = $this->criarLote([$this->animais[0]], 'A', 'criar-a');
        $b = $this->criarLote([$this->animais[1]], 'B', 'criar-b');

        try {
            $this->lotes->colocar($this->dono, $this->fazenda, $b, [$this->animais[2], $this->animais[0]], 'colocar-ruim');
            $this->fail('animal de outro lote devia ser recusado');
        } catch (DomainException) {
        }
        $this->assertNull($this->loteDe($this->animais[2]), 'nada_do_pedido_foi_gravado');
        $this->assertSame($a, $this->loteDe($this->animais[0]));

        $this->lotes->tirar($this->dono, $this->fazenda, $a, [$this->animais[0]], 'tirar-a');
        $this->lotes->colocar($this->dono, $this->fazenda, $b, [$this->animais[0]], 'colocar-b');
        $this->assertSame($b, $this->loteDe($this->animais[0]));
    }

    public function test_colocar_recusa_animal_vendido_e_de_outra_fazenda(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[2]], 3000.00, '2026-12-05 10:00:00', 'venda-1');
        [$outraFazenda] = $this->fazendaComDono('Fazenda Serra Azul', 'beto@x.com');
        $alheio = $this->animalSemLote($outraFazenda, 1200.00)->id;

        foreach ([$this->animais[2], $alheio] as $i => $recusado) {
            try {
                $this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1], $recusado], "colocar-{$i}");
                $this->fail("animal {$recusado} devia ser recusado");
            } catch (DomainException) {
            }
        }

        $this->assertNull($this->loteDe($this->animais[1]));
        $this->assertNull($this->loteDe($alheio));
        $this->assertCount(1, $this->historico($lote));
    }

    public function test_tirar_animais_do_lote_guarda_historico_e_evento_e_o_custo_fica_no_animal(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1], $this->animais[2]]);

        $this->lotes->tirar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'tirar-1');

        $this->assertNull($this->loteDe($this->animais[1]));
        $this->assertEqualsWithDelta(3420.00, (float) Animal::find($this->animais[1])->custo_aquisicao, 0.001);
        $this->assertSame(2, $this->qtdDoLote($lote));
        $this->assertEqualsWithDelta(4560.00, $this->somaDoLote($lote), 0.001);
        $this->assertSame('retirados', $this->historico($lote)[1]['tipo']);
        $this->assertSame([$this->animais[1]], $this->historico($lote)[1]['animal_ids']);
        $this->assertSame(1, EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'lote_animais_retirados')->count());
    }

    public function test_tirar_recusa_animal_que_nao_e_deste_lote_ou_nao_esta_ativo_sem_efeito(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1]], 'A', 'criar-a');
        $outro = $this->criarLote([$this->animais[2]], 'B', 'criar-b');
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[1]], 3600.00, '2026-12-05 10:00:00', 'venda-1');

        foreach ([$this->animais[2], $this->animais[3], $this->animais[1]] as $i => $recusado) {
            try {
                $this->lotes->tirar($this->dono, $this->fazenda, $lote, [$this->animais[0], $recusado], "tirar-{$i}");
                $this->fail("animal {$recusado} devia ser recusado");
            } catch (DomainException) {
            }
        }

        $this->assertSame($lote, $this->loteDe($this->animais[0]), 'nada_do_pedido_foi_gravado');
        $this->assertSame($outro, $this->loteDe($this->animais[2]));
        $this->assertCount(1, $this->historico($lote));
    }

    public function test_desfazer_deixa_todos_sem_lote_inclusive_quem_saiu_e_guarda_quem_estava(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1], $this->animais[2]]);
        app(VendaService::class)->registrar($this->dono, $this->fazenda, [$this->animais[1]], 3600.00, '2026-12-05 10:00:00', 'venda-1');

        $r = $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertNotNull($r['lote']->fresh()->desfeito_em);
        foreach ([0, 1, 2] as $i) {
            $this->assertNull($this->loteDe($this->animais[$i]), "animal_{$i}_sem_lote");
        }
        $this->assertSame('vendido', Animal::find($this->animais[1])->status, 'o_status_nao_muda');
        $ultimo = $this->historico($lote)[1];
        $this->assertSame('desfeito', $ultimo['tipo']);
        $this->assertEqualsCanonicalizing([$this->animais[0], $this->animais[1], $this->animais[2]], $ultimo['animal_ids'], 'o_historico_guarda_quem_estava');
        $this->assertSame(1, EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'lote_desfeito')->count());
        $this->assertEqualsWithDelta(1850.00, (float) Animal::find($this->animais[0])->custo_aquisicao, 0.001, 'desfazer_nao_muda_custo');
    }

    public function test_lote_desfeito_nao_recebe_nem_perde_animal_nem_se_desfaz_de_novo(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);
        $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1');

        $acoes = [
            fn () => $this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'c'),
            fn () => $this->lotes->tirar($this->dono, $this->fazenda, $lote, [$this->animais[0]], 't'),
            fn () => $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'd-outra-chave'),
        ];
        foreach ($acoes as $i => $acao) {
            try {
                $acao();
                $this->fail("acao {$i} num lote desfeito devia ser recusada");
            } catch (DomainException) {
            }
        }

        $this->assertNull($this->loteDe($this->animais[1]));
        $this->assertCount(2, $this->historico($lote), 'so_criado_e_desfeito');
    }

    public function test_lote_desfeito_nao_vai_para_piquete(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);
        $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1');
        $piquete = Piquete::create(['fazenda_id' => $this->fazenda, 'nome' => 'Piquete 1', 'dias_descanso' => 20])->id;

        try {
            app(MovimentoPastagemService::class)->mover($this->dono, $this->fazenda, [
                'fazenda_id' => $this->fazenda, 'data' => HojeDaFazenda::de($this->fazenda)->data(), 'chave_idempotencia' => 'mover-1',
                'selecao' => ['tipo' => 'lote', 'lote_id' => $lote],
                'destinos' => [['piquete_id' => $piquete]],
            ]);
            $this->fail('lote desfeito devia ser recusado no mover');
        } catch (DomainException $e) {
            $this->assertSame('Escolha os animais.', $e->getMessage());
        }

        $this->assertSame(0, DB::table('movimentos_pastagem')->count());
        $this->assertSame(0, DB::table('movimento_pastagem_animais')->count());
        $this->assertNull(DB::table('animais')->where('id', $this->animais[0])->value('piquete_id'));
        $this->assertSame(0, EventoDominio::where('tipo', 'animais_movidos')->count());
    }

    public function test_correcao_depois_do_desfazer_devolve_o_animal_sem_lote(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1]]);
        $vendas = app(VendaService::class);
        $venda = $vendas->registrar($this->dono, $this->fazenda, [$this->animais[0], $this->animais[1]], 6000.00, '2026-12-05 10:00:00', 'venda-1')['venda'];
        $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1');

        $correcao = $vendas->corrigir($this->dono, $venda->id, [$this->animais[1]], 3900.00, 'corr-1')['correcao'];

        $voltou = Animal::find($this->animais[0]);
        $this->assertSame('ativo', $voltou->status);
        $this->assertNull($voltou->lote_id, 'nenhum_animal_aponta_para_lote_desfeito');
        $this->assertEqualsWithDelta(1850.00, (float) $voltou->custo_aquisicao, 0.001);
        $this->assertEqualsWithDelta(3420.00, (float) $correcao->cpv, 0.001);
    }

    public function test_historico_guarda_quem_fez_e_quando(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);

        $linha = DB::table('lote_historico')->where('lote_id', $lote)->sole();

        $this->assertSame($this->dono, (int) $linha->usuario_id);
        $this->assertSame($this->fazenda, (int) $linha->fazenda_id);
        $this->assertNotNull($linha->created_at);
    }

    public function test_reenvio_de_cada_acao_devolve_o_ja_feito_sem_repetir(): void
    {
        $primeiro = $this->lotes->criar($this->dono, $this->fazenda, 'Lote', [$this->animais[0]], 'criar-1');
        $reenvioCriar = $this->lotes->criar($this->dono, $this->fazenda, 'Lote', [$this->animais[0]], 'criar-1');
        $lote = $primeiro['lote']->id;
        $this->assertTrue($reenvioCriar['reenvio_detectado']);
        $this->assertSame($lote, $reenvioCriar['lote']->id);

        $this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'colocar-1');
        $this->assertTrue($this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'colocar-1')['reenvio_detectado']);

        $this->lotes->tirar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'tirar-1');
        $this->assertTrue($this->lotes->tirar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'tirar-1')['reenvio_detectado']);

        $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1');
        $this->assertTrue($this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-1')['reenvio_detectado']);

        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertSame(['criado', 'colocados', 'retirados', 'desfeito'], array_column($this->historico($lote), 'tipo'));
        foreach (['lote_criado', 'lote_animais_colocados', 'lote_animais_retirados', 'lote_desfeito'] as $tipo) {
            $this->assertSame(1, EventoDominio::where('tipo', $tipo)->count(), "um_evento_{$tipo}");
        }
    }

    public function test_criar_com_a_mesma_chave_e_os_mesmos_animais_devolve_o_reenvio_sem_nada_a_mais(): void
    {
        $primeiro = $this->lotes->criar($this->dono, $this->fazenda, 'Lote', [$this->animais[0], $this->animais[1]], 'chave-unica');

        $segundo = $this->lotes->criar($this->dono, $this->fazenda, 'Lote', [$this->animais[0], $this->animais[1]], 'chave-unica');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['lote']->id, $segundo['lote']->id);
        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertSame(1, DB::table('lote_historico')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'lote_criado')->count());
    }

    /**
     * Simula o outro pedido da mesma chave gravado entre a conferência de fora e a
     * transação: no primeiro select em lote_historico, chama $outro uma vez. Guarda a
     * releitura de dentro da transação (DA10); o deadlock em si se prova no MySQL.
     */
    private function comOutroPedidoNaConferencia(callable $outro, callable $acao): array
    {
        $feito = false;
        DB::listen(function ($query) use (&$feito, $outro) {
            if (! $feito && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'lote_historico')) {
                $feito = true;
                $outro();
            }
        });

        $r = $acao();
        $this->assertTrue($feito, 'o_outro_pedido_foi_gravado_na_conferencia');

        return $r;
    }

    public function test_criar_com_o_outro_pedido_da_mesma_chave_gravado_entre_a_conferencia_e_a_transacao_devolve_o_reenvio(): void
    {
        $ids = [$this->animais[0], $this->animais[1]];
        $criar = fn () => $this->lotes->criar($this->dono, $this->fazenda, 'Lote', $ids, 'chave-corrida');

        $r = $this->comOutroPedidoNaConferencia($criar, $criar);

        $this->assertTrue($r['reenvio_detectado']);
        $this->assertSame(1, DB::table('lotes')->count());
        $this->assertSame(1, DB::table('lote_historico')->where('tipo', 'criado')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'lote_criado')->count());
        $this->assertSame($r['lote']->id, $this->loteDe($this->animais[0]));
    }

    public function test_colocar_com_o_outro_pedido_da_mesma_chave_gravado_entre_a_conferencia_e_a_transacao_devolve_o_reenvio(): void
    {
        $lote = $this->criarLote([$this->animais[0]]);
        $colocar = fn () => $this->lotes->colocar($this->dono, $this->fazenda, $lote, [$this->animais[1]], 'colocar-corrida');

        $r = $this->comOutroPedidoNaConferencia($colocar, $colocar);

        $this->assertTrue($r['reenvio_detectado']);
        $this->assertSame($lote, $r['lote']->id);
        $this->assertSame(1, DB::table('lote_historico')->where('tipo', 'colocados')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'lote_animais_colocados')->count());
        $this->assertSame($lote, $this->loteDe($this->animais[1]));
    }

    public function test_desfazer_com_o_outro_pedido_da_mesma_chave_gravado_entre_a_conferencia_e_a_transacao_devolve_o_reenvio(): void
    {
        $lote = $this->criarLote([$this->animais[0], $this->animais[1]]);
        $desfazer = fn () => $this->lotes->desfazer($this->dono, $this->fazenda, $lote, 'desfazer-corrida');

        $r = $this->comOutroPedidoNaConferencia($desfazer, $desfazer);

        $this->assertTrue($r['reenvio_detectado']);
        $this->assertSame($lote, $r['lote']->id);
        $this->assertSame(1, DB::table('lote_historico')->where('tipo', 'desfeito')->count());
        $this->assertSame(1, EventoDominio::where('tipo', 'lote_desfeito')->count());
    }

    public function test_mesma_chave_em_fazendas_diferentes_sao_acoes_independentes(): void
    {
        [$fazendaB, $donoB] = $this->fazendaComDono('Fazenda Serra Azul', 'beto@x.com');
        $animalB = $this->animalSemLote($fazendaB, 1200.00)->id;

        $a = $this->lotes->criar($this->dono, $this->fazenda, 'Lote', [$this->animais[0]], 'chave-igual');
        $b = $this->lotes->criar($donoB, $fazendaB, 'Lote', [$animalB], 'chave-igual');

        $this->assertFalse($a['reenvio_detectado']);
        $this->assertFalse($b['reenvio_detectado']);
        $this->assertNotSame($a['lote']->id, $b['lote']->id);
    }

    public function test_usuario_de_outra_fazenda_e_lote_de_outra_fazenda_sao_recusados(): void
    {
        [$fazendaB, $donoB] = $this->fazendaComDono('Fazenda Serra Azul', 'beto@x.com');
        $loteA = $this->criarLote([$this->animais[0]]);

        $acoes = [
            fn () => $this->lotes->criar($donoB, $this->fazenda, 'Lote', [$this->animais[1]], 'x1'),
            fn () => $this->lotes->colocar($donoB, $fazendaB, $loteA, [$this->animalSemLote($fazendaB, 500.00)->id], 'x2'),
            fn () => $this->lotes->tirar($donoB, $fazendaB, $loteA, [$this->animais[0]], 'x3'),
            fn () => $this->lotes->desfazer($donoB, $fazendaB, $loteA, 'x4'),
        ];
        foreach ($acoes as $i => $acao) {
            try {
                $acao();
                $this->fail("acao {$i} devia ser recusada");
            } catch (DomainException) {
            }
        }

        $this->assertSame($loteA, $this->loteDe($this->animais[0]));
        $this->assertNull(DB::table('lotes')->where('id', $loteA)->value('desfeito_em'));
        $this->assertCount(1, $this->historico($loteA));
    }
}
