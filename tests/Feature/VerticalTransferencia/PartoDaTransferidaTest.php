<?php

namespace Tests\Feature\VerticalTransferencia;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\Rebanho\FatoQueSegura;
use App\Support\Rebanho\FraseDoFato;
use App\Support\Rebanho\PartosDoRebanho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalTransferenciaFazenda\Concerns\PreparaTransferencia;
use Tests\TestCase;

/**
 * PT1.01: o dia do parto da cria que veio por transferência é o do nascimento dela na fazenda de origem (a raiz da cadeia de
 * `transferencia_animal`), nunca o dia da transferência, que é só a entrada no rebanho (INV-072). Só a leitura muda. Os dias são
 * diferentes entre si em todos os casos.
 */
class PartoDaTransferidaTest extends TestCase
{
    use PreparaTransferencia;
    use RefreshDatabase;

    private int $terceira;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAsDuasFazendas();
    }

    private function umaTerceiraFazenda(): int
    {
        $id = Fazenda::create(['nome' => 'Fazenda Três Barras', 'titular_id' => $this->titularId])->id;
        Papel::create(['usuario_id' => $this->usuarioId, 'fazenda_id' => $id, 'papel' => 'dono']);

        return $this->terceira = $id;
    }

    private function mae(array $extra = []): Animal
    {
        return $this->animalNaOrigem($extra + ['data_entrada' => $this->dia(200)]);
    }

    private function cria(Animal $mae, string $nasceu, array $extra = []): Animal
    {
        return $this->animalNaOrigem($extra + ['mae_id' => $mae->id, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $nasceu, 'categoria' => 'bezerro']);
    }

    /** @return list<string> */
    private function partosDe(int $fazenda, int $mae): array
    {
        return PartosDoRebanho::dias($fazenda, [$mae])[$mae] ?? [];
    }

    public function test_mae_e_cria_transferidas_juntas_o_parto_e_o_dia_do_nascimento_na_origem(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(37));
        $this->transferir([$mae->id, $cria->id], null, $this->dia(5))->assertStatus(201);

        $maeDestino = $this->noDestino($mae->id);
        $this->assertSame($this->dia(5), substr((string) DB::table('animais')->where('id', $this->noDestino($cria->id))->value('data_entrada'), 0, 10));
        $this->assertSame([$this->dia(37)], $this->partosDe($this->destino, $maeDestino));
    }

    public function test_mae_transferida_antes_e_a_cria_depois_o_parto_continua_o_do_nascimento(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(41));
        $this->transferir([$mae->id], null, $this->dia(20), 'so-a-mae')->assertStatus(201);
        $this->transferir([$cria->id], null, $this->dia(6), 'so-a-cria')->assertStatus(201);

        $this->assertSame([$this->dia(41)], $this->partosDe($this->destino, $this->noDestino($mae->id)));
    }

    public function test_duas_transferencias_seguidas_a_b_c(): void
    {
        $c = $this->umaTerceiraFazenda();
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(53));
        $this->transferir([$mae->id, $cria->id], null, $this->dia(30), 'a-b')->assertStatus(201);
        $maeB = $this->noDestino($mae->id);
        $criaB = $this->noDestino($cria->id);
        $this->transferir([$maeB, $criaB], $c, $this->dia(9), 'b-c', $this->destino)->assertStatus(201);

        $this->assertSame([$this->dia(53)], $this->partosDe($c, $this->noDestino($maeB)));
        $this->assertSame([$this->dia(53)], $this->partosDe($this->destino, $maeB), 'a cria de B virou transferida, mas o parto de B continua o do nascimento');
    }

    public function test_a_novilha_transferida_com_a_cria_mostra_o_dia_do_parto_no_passar_para_vaca(): void
    {
        $novilha = $this->mae(['categoria' => 'jovem']);
        $cria = $this->cria($novilha, $this->dia(47));
        $this->transferir([$novilha->id, $cria->id], null, $this->dia(4))->assertStatus(201);
        $novilhaDestino = $this->noDestino($novilha->id);

        $sugestoes = app(PendenciasDoRebanho::class)->de($this->usuarioId, $this->destino)['sugestoes'];
        $this->assertSame([['animal_id' => $novilhaDestino, 'frase' => "A novilha nº {$novilhaDestino} pariu em {$this->br($this->dia(47))}. Passar para vaca?"]], $sugestoes);
    }

    public function test_o_exame_positivo_no_destino_no_dia_da_transferencia_nao_fica_marcado_com_parto(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(33));
        $this->transferir([$mae->id, $cria->id], null, $this->dia(8))->assertStatus(201);
        $maeDestino = $this->noDestino($mae->id);
        $exame = ConfirmacaoPrenhez::create([
            'fazenda_id' => $this->destino, 'vaca_id' => $maeDestino, 'resultado' => 'positivo', 'tipo_exame' => 'toque',
            'data_confirmacao' => $this->dia(8), 'chave_idempotencia' => 'exame-do-destino',
        ]);

        $marcadas = PartosDoRebanho::registradoEm($this->destino, [(object) ['id' => $exame->id, 'vaca_id' => $maeDestino, 'resultado' => 'positivo', 'data_confirmacao' => $this->dia(8)]]);
        $this->assertSame([], $marcadas);
    }

    public function test_gemeos_transferidos_contam_um_dia_so(): void
    {
        $mae = $this->mae();
        $a = $this->cria($mae, $this->dia(29));
        $b = $this->cria($mae, $this->dia(29));
        $this->transferir([$mae->id, $a->id, $b->id], null, $this->dia(7))->assertStatus(201);

        $this->assertSame([$this->dia(29)], $this->partosDe($this->destino, $this->noDestino($mae->id)));
    }

    public function test_a_transferencia_desfeita_nao_deixa_parto_no_destino_e_a_origem_continua_com_o_dela(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(61));
        $this->transferir([$mae->id], null, $this->dia(20), 'so-a-mae')->assertStatus(201);
        $maeDestino = $this->noDestino($mae->id);
        $transferencia = (int) $this->transferir([$cria->id], null, $this->dia(3), 'so-a-cria')->assertStatus(201)->json('transferencia.id');
        $this->assertSame([$this->dia(61)], $this->partosDe($this->destino, $maeDestino));
        $this->assertSame([$this->dia(61)], $this->partosDe($this->fazenda, $mae->id));

        $this->desfazerTransferencia($transferencia)->assertStatus(201);

        $this->assertSame([], $this->partosDe($this->destino, $maeDestino));
        $this->assertSame([$this->dia(61)], $this->partosDe($this->fazenda, $mae->id));
    }

    public function test_a_cria_nascida_na_fazenda_continua_igual(): void
    {
        $mae = $this->mae();
        $this->cria($mae, $this->dia(23));
        $this->cria($mae, $this->dia(75));

        $this->assertSame([$this->dia(75), $this->dia(23)], $this->partosDe($this->fazenda, $mae->id));
    }

    public function test_a_raiz_sem_data_nao_da_parto_nem_volta_para_o_dia_da_transferencia(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(45));
        $this->transferir([$mae->id, $cria->id], null, $this->dia(6))->assertStatus(201);
        DB::table('animais')->where('id', $cria->id)->update(['data_entrada' => null]);

        $this->assertSame([], $this->partosDe($this->destino, $this->noDestino($mae->id)));
    }

    public function test_o_numero_de_consultas_nao_depende_de_quantas_crias(): void
    {
        $c = $this->umaTerceiraFazenda();
        $contagem = [];
        foreach ([3, 12] as $quantas) {
            $mae = $this->mae();
            $ids = [$mae->id];
            for ($i = 0; $i < $quantas; $i++) {
                $ids[] = $this->cria($mae, $this->dia(90 + $quantas + $i))->id;
            }
            $this->transferir($ids, null, $this->dia(30), "ab-{$quantas}")->assertStatus(201);
            $noB = array_map(fn (int $id) => $this->noDestino($id), $ids);
            $this->transferir($noB, $c, $this->dia(10), "bc-{$quantas}", $this->destino)->assertStatus(201);

            DB::flushQueryLog();
            DB::enableQueryLog();
            PartosDoRebanho::dias($this->destino, [$noB[0]]);
            $contagem['um_nivel'][$quantas] = count(DB::getQueryLog());
            DB::flushQueryLog();
            PartosDoRebanho::dias($c);
            $contagem['dois_niveis'][$quantas] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame($contagem['um_nivel'][3], $contagem['um_nivel'][12]);
        $this->assertSame($contagem['dois_niveis'][3], $contagem['dois_niveis'][12]);
    }

    // ---- PT1.02: o fato que segura (FatoQueSegura::nascimentoComMae) ------------------------------

    public function test_desfazer_a_transferencia_de_mae_e_cria_juntas_passa_e_as_duas_voltam(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(52));
        $transferencia = (int) $this->transferir([$mae->id, $cria->id], null, $this->dia(4))->assertStatus(201)->json('transferencia.id');

        $this->desfazerTransferencia($transferencia)->assertStatus(201);

        $this->assertSame('ativo', DB::table('animais')->where('id', $mae->id)->value('status'));
        $this->assertSame('ativo', DB::table('animais')->where('id', $cria->id)->value('status'));
    }

    public function test_o_parto_de_verdade_no_destino_depois_da_transferencia_continua_segurando(): void
    {
        $mae = $this->mae(['data_entrada' => $this->dia(450)]);
        $cria = $this->cria($mae, $this->dia(400)); // 330 dias ou mais antes do parto no destino (INV-073)
        $transferencia = (int) $this->transferir([$mae->id, $cria->id], null, $this->dia(9))->assertStatus(201)->json('transferencia.id');
        $maeDestino = $this->noDestino($mae->id);
        $nasceu = app(NascimentoService::class)->registrar($this->usuarioId, $this->destino, [['mae_id' => $maeDestino, 'sexo' => 'macho']], $this->dia(2, $this->destino), 'parto-no-destino');
        $filhote = (int) DB::table('animais')->where('mae_id', $maeDestino)->where('fazenda_id', $this->destino)->where('data_entrada', 'like', $this->dia(2).'%')->value('id');

        $resposta = $this->desfazerTransferencia($transferencia)->assertStatus(422);
        $this->assertStringContainsString("teve um parto na Fazenda Santa Luzia em {$this->br($this->dia(2))}", (string) $resposta->json('mensagem'));
        $this->assertSame($filhote, $resposta->json('fato.id'));
        $this->assertNotNull($nasceu);
    }

    public function test_o_nascido_morto_no_destino_tambem_segura(): void
    {
        $mae = $this->mae(['data_entrada' => $this->dia(450)]);
        $cria = $this->cria($mae, $this->dia(400)); // 330 dias ou mais antes do parto no destino (INV-073)
        $transferencia = (int) $this->transferir([$mae->id, $cria->id], null, $this->dia(9))->assertStatus(201)->json('transferencia.id');
        $maeDestino = $this->noDestino($mae->id);
        app(NascimentoService::class)->registrar($this->usuarioId, $this->destino, [['mae_id' => $maeDestino, 'nasceu_morto' => true]], $this->dia(3, $this->destino), 'morto-no-destino');

        $resposta = $this->desfazerTransferencia($transferencia)->assertStatus(422);
        $this->assertSame($this->dia(3), $resposta->json('fato.data'));
        $this->assertSame($maeDestino, $resposta->json('fato.animal_id'));
    }

    public function test_a_cria_transferida_nao_esconde_o_parto_de_verdade_e_a_ordem_e_a_do_dia(): void
    {
        $mae = $this->mae(['data_entrada' => $this->dia(450)]);
        $cria = $this->cria($mae, $this->dia(400)); // 330 dias ou mais antes do parto no destino (INV-073)
        $this->transferir([$mae->id, $cria->id], null, $this->dia(9))->assertStatus(201);
        $maeDestino = $this->noDestino($mae->id);
        app(NascimentoService::class)->registrar($this->usuarioId, $this->destino, [['mae_id' => $maeDestino, 'sexo' => 'femea']], $this->dia(5, $this->destino), 'parto-real');

        // desde antes do nascimento na origem: o primeiro é o da cria transferida (o dia da raiz), não o da transferência
        $this->assertSame($this->dia(400), FatoQueSegura::primeiro([$maeDestino], $this->dia(410))['data']);
        // desde depois do nascimento na origem e da transferência: só o parto de verdade
        $fato = FatoQueSegura::primeiro([$maeDestino], $this->dia(8));
        $this->assertSame($this->dia(5), $fato['data']);
        $this->assertSame('nascimento', $fato['tipo']);
    }

    public function test_a_cria_transferida_nao_segura_um_dia_depois_do_nascimento_dela(): void
    {
        $mae = $this->mae();
        $cria = $this->cria($mae, $this->dia(52));
        $this->transferir([$mae->id, $cria->id], null, $this->dia(9))->assertStatus(201);
        $maeDestino = $this->noDestino($mae->id);

        $this->assertNull(FatoQueSegura::primeiro([$maeDestino], $this->dia(20), [], ['nascimento']));
        $this->assertNull(FatoQueSegura::primeiro([$maeDestino], $this->dia(9), [], ['nascimento']));
    }

    // ---- PT1.03: a cria que chegou por outra transferência que a da mãe --------------------------

    /** A vaca vai sozinha (T1), depois a cria (T2). @return array{mae: int, cria: int, t1: int, t2: int, maeDestino: int, criaDestino: int} */
    private function vacaECriaPorDuasTransferencias(int $nasceu = 52, int $t1 = 20, int $t2 = 9): array
    {
        $mae = $this->mae(['categoria' => 'adulto', 'data_entrada' => $this->dia(max(200, $nasceu + 50))]);
        $cria = $this->cria($mae, $this->dia($nasceu), ['sexo' => 'macho']);
        $a = (int) $this->transferir([$mae->id], null, $this->dia($t1), 'so-a-vaca')->assertStatus(201)->json('transferencia.id');
        $b = (int) $this->transferir([$cria->id], null, $this->dia($t2), 'so-a-cria')->assertStatus(201)->json('transferencia.id');

        return ['mae' => $mae->id, 'cria' => $cria->id, 't1' => $a, 't2' => $b, 'maeDestino' => $this->noDestino($mae->id), 'criaDestino' => $this->noDestino($cria->id)];
    }

    public function test_desfazer_a_transferencia_da_vaca_com_a_cria_chegada_depois_e_recusado(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias();
        $this->assertSame($x['maeDestino'], (int) DB::table('animais')->where('id', $x['criaDestino'])->value('mae_id'));

        $resposta = $this->desfazerTransferencia($x['t1'])->assertStatus(422);

        $this->assertSame(
            "Não dá para desfazer: o bezerro nº {$x['criaDestino']}, cria da vaca nº {$x['maeDestino']}, chegou à Fazenda Santa Luzia em {$this->br($this->dia(9))} por outra transferência. Desfaça essa transferência antes.",
            $resposta->json('mensagem')
        );
        $this->assertSame(['tipo' => 'cria_transferida', 'id' => $x['t2'], 'animal_id' => $x['criaDestino'], 'data' => $this->dia(9)], $resposta->json('fato'));
        $this->assertSame('ativo', DB::table('animais')->where('id', $x['maeDestino'])->value('status'));
    }

    public function test_desfeita_a_transferencia_da_cria_primeiro_desfazer_a_da_vaca_passa(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias(61, 25, 7);

        $this->desfazerTransferencia($x['t2'], 'desfaz-t2')->assertStatus(201);
        $this->desfazerTransferencia($x['t1'], 'desfaz-t1')->assertStatus(201);

        $this->assertSame('ativo', DB::table('animais')->where('id', $x['mae'])->value('status'));
    }

    public function test_a_frase_dos_outros_desfazeres_nao_leva_o_nome_da_fazenda(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias(44, 18, 6);

        $fato = FatoQueSegura::primeiro([$x['maeDestino']], $this->dia(18));
        $this->assertSame('cria_transferida', $fato['tipo']);
        $this->assertSame(
            "Não dá para desfazer: o bezerro nº {$x['criaDestino']}, cria da vaca nº {$x['maeDestino']}, chegou por outra transferência em {$this->br($this->dia(6))}. Desfaça essa transferência antes.",
            FraseDoFato::de($fato)
        );
    }

    public function test_o_parto_de_verdade_no_destino_continua_segurando_com_a_cria_chegada_depois(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias(400, 22, 11);
        app(NascimentoService::class)->registrar($this->usuarioId, $this->destino, [['mae_id' => $x['maeDestino'], 'sexo' => 'femea']], $this->dia(3, $this->destino), 'parto-real-2');

        $resposta = $this->desfazerTransferencia($x['t1'])->assertStatus(422);

        // o primeiro pela ordem do dia é a cria chegada (dia 11), antes do parto de verdade (dia 3)
        $this->assertSame('cria_transferida', $resposta->json('fato.tipo'));
        $depois = FatoQueSegura::primeiro([$x['maeDestino']], $this->dia(10));
        $this->assertSame(['nascimento', $this->dia(3)], [$depois['tipo'], $depois['data']]);
    }

    public function test_a_cria_chegada_antes_do_desde_nao_segura(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias(55, 27, 13);

        $this->assertNull(FatoQueSegura::primeiro([$x['maeDestino']], $this->dia(12), [], ['nascimento']));
        $this->assertSame('cria_transferida', FatoQueSegura::primeiro([$x['maeDestino']], $this->dia(13), [], ['nascimento'])['tipo']);
    }

    public function test_a_saida_da_vaca_antes_da_chegada_da_cria_e_recusada_e_no_dia_dela_passa(): void
    {
        $x = $this->vacaECriaPorDuasTransferencias(58, 30, 12);
        $mortes = app(MorteService::class);

        try {
            $mortes->registrar($this->usuarioId, $this->destino, [$x['maeDestino']], 'raio', $this->dia(17), 'morte-antes');
            $this->fail('A saída antes da chegada da cria devia ser recusada.');
        } catch (\DomainException $e) {
            $this->assertSame(
                "O bezerro nº {$x['criaDestino']}, cria da vaca nº {$x['maeDestino']}, chegou por outra transferência em {$this->br($this->dia(12))}. A data não pode ser antes disso.",
                $e->getMessage()
            );
        }
        $this->assertSame('ativo', DB::table('animais')->where('id', $x['maeDestino'])->value('status'));
        $this->assertSame(0, DB::table('mortes')->count());

        $mortes->registrar($this->usuarioId, $this->destino, [$x['maeDestino']], 'raio', $this->dia(12), 'morte-no-dia');
        $this->assertSame('morto', DB::table('animais')->where('id', $x['maeDestino'])->value('status'));
    }
}
