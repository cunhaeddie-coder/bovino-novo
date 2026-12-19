<?php

namespace Tests\Feature\VerticalNascimento;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Nascimento;
use App\Services\Desfazer\DesfazerDesmamaService;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\DesmamaService;
use App\Services\NascimentoService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Support\Rebanho\PartosDoRebanho;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalTransferenciaFazenda\Concerns\PreparaTransferencia;
use Tests\TestCase;

/**
 * Item do parto (IPA-A2, DPA3, LPA2, LPA6, PA5): os partos de uma mãe contam PELO BEZERRO (a mãe de hoje dele, o dia pela raiz da
 * cadeia de transferências), só o nascido morto conta pela linha de `nascimentos`. Depois de corrigir a mãe de um bezerro:
 *  - a mãe de antes fica livre (o parto dela some, e ela aceita outro a 100 dias do dia do bezerro); a nova passa a ter o parto;
 *  - o "Passar para vaca?", o parto previsto (`registradoEm`) e o `fatosDoSexo` acompanham a correção;
 *  - a linha com nascido morto continua contando para a mãe do registro;
 *  - a cria transferida conta pelo dia da raiz, nunca pelo da transferência.
 * E os desfazeres (PA5): as regras novas nunca seguram um desfazer (desfazer o parto libera o intervalo; relançar no mesmo dia, com
 * todos, passa; desfazer a desmama de uma novilha que já pariu passa e ela volta a bezerra).
 * Escritos antes do código (IPA-A5/A7): o que muda de resposta falha hoje. Dias e valores diferentes entre si (R3); `dia(n)` é n dias antes de hoje.
 */
class PartosPeloBezerroTest extends TestCase
{
    use PreparaTransferencia;
    use RefreshDatabase;

    private int $chave = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAsDuasFazendas();
    }

    private function chave(): string
    {
        return 'pelo-bezerro-'.++$this->chave;
    }

    private function vaca(array $extra = [], ?int $fazenda = null): Animal
    {
        return $this->animalNaOrigem($extra + ['sexo' => 'femea', 'categoria' => 'adulto', 'data_entrada' => $this->dia(900)], $fazenda);
    }

    private function novilha(array $extra = []): Animal
    {
        return $this->vaca($extra + ['categoria' => 'jovem']);
    }

    /**
     * Um parto da mãe `$diasAtras` dias antes de hoje: a linha de `nascimentos` e os bezerros vivos (mais os `$mortos`).
     *
     * @return list<Animal>
     */
    private function parto(Animal $mae, int $diasAtras, int $vivos = 1, int $mortos = 0): array
    {
        $dia = $this->dia($diasAtras);
        $crias = [];
        for ($i = 0; $i < $vivos; $i++) {
            $crias[] = $this->animalNaOrigem([
                'sexo' => $i % 2 === 0 ? 'macho' : 'femea', 'categoria' => 'bezerro', 'mae_id' => $mae->id,
                'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $dia, 'custo_aquisicao' => 0,
            ], (int) $mae->fazenda_id);
        }
        Nascimento::create([
            'fazenda_id' => $mae->fazenda_id, 'mae_id' => $mae->id, 'animal_ids' => array_map(fn ($c) => $c->id, $crias), 'mortos' => $mortos,
            'modo' => 'um_a_um', 'data_nascimento' => $dia.' 08:00:00', 'chave_idempotencia' => 'parto-'.$mae->id.'-'.$diasAtras,
        ]);

        return $crias;
    }

    /** @return list<string> */
    private function partosDe(Animal $mae): array
    {
        return PartosDoRebanho::dias((int) $mae->fazenda_id, [$mae->id])[$mae->id] ?? [];
    }

    private function trocarAMae(int $cria, ?int $mae, ?int $fazenda = null): void
    {
        $this->auth()->postJson("/api/animais/{$cria}/corrigir-cadastro", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'mae_id' => $mae, 'chave_idempotencia' => $this->chave(),
        ])->assertSuccessful();
    }

    private function corrigirOSexo(int $animal, string $sexo, ?int $fazenda = null)
    {
        return $this->auth()->postJson("/api/animais/{$animal}/corrigir-cadastro", [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'sexo' => $sexo, 'chave_idempotencia' => $this->chave(),
        ]);
    }

    // ---- a mãe de antes fica livre, a nova ganha o parto (DPA3, LPA2) ------------------------------

    public function test_depois_de_mover_o_bezerro_o_parto_e_da_mae_nova_e_a_de_antes_fica_livre(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 300);
        $this->assertSame([$this->dia(300)], $this->partosDe($antes), 'o controle: antes da correção o parto é dela');
        $this->assertSame([], $this->partosDe($nova));

        $this->trocarAMae($cria->id, $nova->id);

        $this->assertSame([], $this->partosDe($antes), 'o parto seguiu o bezerro');
        $this->assertSame([$this->dia(300)], $this->partosDe($nova));
    }

    public function test_a_mae_de_antes_aceita_um_parto_a_100_dias_do_dia_do_bezerro_que_saiu(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 300);
        $this->trocarAMae($cria->id, $nova->id);

        $r = app(NascimentoService::class)->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $antes->id, 'sexo' => 'femea']], $this->dia(200), $this->chave());

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame([$this->dia(200)], $this->partosDe($antes), 'só o parto novo é dela');
    }

    public function test_gemeos_numa_linha_a_mae_de_antes_perde_o_parto_so_quando_sai_o_ultimo(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        $outra = $this->vaca();
        [$primeiro, $segundo] = $this->parto($antes, 260, 2);

        $this->trocarAMae($primeiro->id, $nova->id);
        $this->assertSame([$this->dia(260)], $this->partosDe($antes), 'ainda tem um gêmeo');
        $this->assertSame([$this->dia(260)], $this->partosDe($nova));

        $this->trocarAMae($segundo->id, $outra->id);
        $this->assertSame([], $this->partosDe($antes), 'saíram os dois');
        $this->assertSame([$this->dia(260)], $this->partosDe($outra));
    }

    public function test_com_um_nascido_morto_na_mesma_linha_a_mae_de_antes_continua_com_o_parto(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 280, 1, 1);

        $this->trocarAMae($cria->id, $nova->id);

        $this->assertSame([$this->dia(280)], $this->partosDe($antes), 'o nascido morto não tem animal: conta pela linha');
        $this->assertSame([$this->dia(280)], $this->partosDe($nova), 'o vivo conta pelo animal');
    }

    public function test_so_o_nascido_morto_conta_pela_linha_e_o_desfeito_nao_conta(): void
    {
        $mae = $this->vaca();
        $this->parto($mae, 500, 0, 1);
        [$cria] = $this->parto($mae, 150);
        $this->assertSame([$this->dia(500), $this->dia(150)], $this->partosDe($mae));

        $nascimento = Nascimento::where('mae_id', $mae->id)->where('data_nascimento', 'like', $this->dia(150).'%')->firstOrFail();
        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $nascimento->id, $this->chave());

        $this->assertSame([$this->dia(500)], $this->partosDe($mae), 'o parto desfeito não conta (nem a linha, nem o animal)');
        $this->assertSame('desfeito', DB::table('animais')->where('id', $cria->id)->value('status'));
    }

    public function test_o_bezerro_vendido_ou_morto_continua_contando_para_a_mae_de_hoje(): void
    {
        $mae = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($mae, 330);
        DB::table('animais')->where('id', $cria->id)->update(['status' => 'vendido']);
        $this->assertSame([$this->dia(330)], $this->partosDe($mae));

        DB::table('animais')->where('id', $cria->id)->update(['mae_id' => $nova->id, 'status' => 'morto']);
        $this->assertSame([$this->dia(330)], $this->partosDe($nova));
        $this->assertSame([], $this->partosDe($mae), 'a mãe de hoje do bezerro é a que conta');
    }

    // ---- as leituras que acompanham (o "Passar para vaca?" e o parto previsto) ----------------------

    public function test_o_passar_para_vaca_acompanha_a_correcao_da_mae(): void
    {
        $antes = $this->novilha();
        $nova = $this->novilha();
        [$cria] = $this->parto($antes, 100);
        $sugestoes = fn () => app(PendenciasDoRebanho::class)->de($this->usuarioId, $this->fazenda)['sugestoes'];
        $this->assertSame([['animal_id' => $antes->id, 'frase' => "A novilha nº {$antes->id} pariu em {$this->br($this->dia(100))}. Passar para vaca?"]], $sugestoes());

        $this->trocarAMae($cria->id, $nova->id);

        $this->assertSame([['animal_id' => $nova->id, 'frase' => "A novilha nº {$nova->id} pariu em {$this->br($this->dia(100))}. Passar para vaca?"]], $sugestoes());
    }

    public function test_o_parto_previsto_acompanha_a_correcao_da_mae(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 100);
        $exame = fn (Animal $vaca, int $diasAtras, string $chave) => ConfirmacaoPrenhez::create([
            'fazenda_id' => $this->fazenda, 'vaca_id' => $vaca->id, 'resultado' => 'positivo', 'tipo_exame' => 'toque',
            'data_confirmacao' => $this->dia($diasAtras), 'chave_idempotencia' => $chave,
        ]);
        $deAntes = $exame($antes, 380, 'exame-da-antiga');
        $daNova = $exame($nova, 370, 'exame-da-nova');
        $linha = fn (ConfirmacaoPrenhez $e) => (object) ['id' => $e->id, 'vaca_id' => $e->vaca_id, 'resultado' => 'positivo', 'data_confirmacao' => $e->data_confirmacao];
        $marcadas = fn () => PartosDoRebanho::registradoEm($this->fazenda, [$linha($deAntes), $linha($daNova)]);
        $this->assertSame([$deAntes->id => $this->dia(100)], $marcadas(), 'o controle: o parto é da mãe de antes');

        $this->trocarAMae($cria->id, $nova->id);

        $this->assertSame([$daNova->id => $this->dia(100)], $marcadas());
    }

    // ---- o fatosDoSexo (IPA-A7) --------------------------------------------------------------------

    public function test_a_mae_de_antes_sem_cria_viva_nem_morta_corrige_o_sexo(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 300);
        $this->corrigirOSexo($antes->id, 'macho')->assertStatus(422);   // o controle: com o parto, o sexo não se corrige
        $this->trocarAMae($cria->id, $nova->id);

        $this->corrigirOSexo($antes->id, 'macho')->assertSuccessful();

        $this->assertSame('macho', DB::table('animais')->where('id', $antes->id)->value('sexo'));
        $this->corrigirOSexo($nova->id, 'macho')->assertStatus(422);   // e a nova é quem tem o parto agora
    }

    public function test_a_mae_de_antes_com_nascido_morto_na_linha_continua_sem_poder_corrigir_o_sexo(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$cria] = $this->parto($antes, 300, 1, 1);
        $this->trocarAMae($cria->id, $nova->id);

        $resposta = $this->corrigirOSexo($antes->id, 'macho');

        $resposta->assertStatus(422);
        $this->assertStringStartsWith("O sexo não se corrige: a vaca nº {$antes->id} ", $resposta->json('mensagem'));
        $this->assertStringContainsString($this->br($this->dia(300)), $resposta->json('mensagem'));
    }

    public function test_a_cria_transferida_mostra_o_dia_da_raiz_no_fato_do_sexo_da_mae_nova(): void
    {
        // A cria nasceu na origem (dia 37) e chegou ao destino sozinha (dia 5); no destino ganha uma mãe que nunca saiu de lá.
        $deOrigem = $this->vaca();
        [$cria] = $this->parto($deOrigem, 37);
        $this->transferir([$cria->id], null, $this->dia(5))->assertStatus(201);
        $criaDestino = $this->noDestino($cria->id);
        $maeDoDestino = $this->vaca([], $this->destino);
        $this->trocarAMae($criaDestino, $maeDoDestino->id, $this->destino);

        $resposta = $this->corrigirOSexo($maeDoDestino->id, 'macho', $this->destino);

        $resposta->assertStatus(422);
        $this->assertStringStartsWith("O sexo não se corrige: a vaca nº {$maeDoDestino->id} teve um parto em ", $resposta->json('mensagem'));
        $this->assertStringContainsString($this->br($this->dia(37)), $resposta->json('mensagem'), 'o dia do parto é o da raiz');
        $this->assertStringNotContainsString($this->br($this->dia(5)), $resposta->json('mensagem'), 'nunca o da transferência');
    }

    // ---- a correção da mãe e o dia da raiz (P1 = A, DPA6) -------------------------------------------

    public function test_o_bezerro_transferido_confere_o_intervalo_pelo_dia_da_raiz(): void
    {
        $mae = $this->vaca();
        [$cria] = $this->parto($mae, 400);
        $this->transferir([$mae->id, $cria->id], null, $this->dia(5))->assertStatus(201);
        $criaDestino = $this->noDestino($cria->id);
        $this->assertSame($this->dia(5), substr((string) DB::table('animais')->where('id', $criaDestino)->value('data_entrada'), 0, 10), 'o controle: a entrada é o dia da transferência');

        // 60 dias do dia da raiz (400): recusa, e cita o parto de 460. Pelo dia da transferência (5) seriam 455 dias e passaria.
        $perto = $this->vaca([], $this->destino);
        $this->parto($perto, 460);
        $resposta = $this->auth()->postJson("/api/animais/{$criaDestino}/corrigir-cadastro", [
            'fazenda_id' => $this->destino, 'mae_id' => $perto->id, 'chave_idempotencia' => $this->chave(),
        ]);
        $resposta->assertStatus(422);
        $this->assertSame("A vaca nº {$perto->id} pariu em {$this->br($this->dia(460))}. Entre dois partos da mesma vaca, passam pelo menos 8 meses.", $resposta->json('mensagem'));

        // 295 dias do dia da raiz: passa. Pelo dia da transferência (5) seriam 100 dias e recusaria.
        $longe = $this->vaca([], $this->destino);
        $this->parto($longe, 105);
        $this->auth()->postJson("/api/animais/{$criaDestino}/corrigir-cadastro", [
            'fazenda_id' => $this->destino, 'mae_id' => $longe->id, 'chave_idempotencia' => $this->chave(),
        ])->assertSuccessful();
        $this->assertSame($longe->id, (int) DB::table('animais')->where('id', $criaDestino)->value('mae_id'));
    }

    // ---- os desfazeres (PA5, LPA6) -----------------------------------------------------------------------

    public function test_desfazer_o_parto_e_lancar_de_novo_no_mesmo_dia_com_todos_passa(): void
    {
        $mae = $this->vaca();
        $nascimentos = app(NascimentoService::class);
        $primeiro = $nascimentos->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'macho']], $this->dia(30), $this->chave());
        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $primeiro['nascimento']->id, $this->chave());

        $segundo = $nascimentos->registrar($this->usuarioId, $this->fazenda, [
            ['mae_id' => $mae->id, 'sexo' => 'macho', 'peso_nascimento' => 31.5],
            ['mae_id' => $mae->id, 'sexo' => 'femea', 'peso_nascimento' => 28.5],
        ], $this->dia(30), $this->chave());

        $this->assertFalse($segundo['reenvio_detectado']);
        $this->assertCount(2, $segundo['nascimento']->animal_ids);
        $this->assertSame([$this->dia(30)], $this->partosDe($mae), 'um parto só, com os dois');
        $this->assertSame(2, DB::table('animais')->where('mae_id', $mae->id)->where('status', 'ativo')->count());
    }

    public function test_desfazer_um_parto_libera_o_intervalo_para_o_outro(): void
    {
        $mae = $this->vaca();
        $nascimentos = app(NascimentoService::class);
        $primeiro = $nascimentos->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'femea']], $this->dia(500), $this->chave());
        try {
            $nascimentos->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'macho']], $this->dia(400), $this->chave());
            $this->fail('100 dias depois do outro parto é recusado');
        } catch (DomainException $e) {
            $this->assertSame("A vaca nº {$mae->id} pariu em {$this->br($this->dia(500))}. Entre dois partos da mesma vaca, passam pelo menos 8 meses.", $e->getMessage());
        }

        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $primeiro['nascimento']->id, $this->chave());
        $segundo = $nascimentos->registrar($this->usuarioId, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'macho']], $this->dia(400), $this->chave());

        $this->assertFalse($segundo['reenvio_detectado']);
        $this->assertSame([$this->dia(400)], $this->partosDe($mae));
    }

    /**
     * LPA6: o caminho que deixa uma mãe bezerra de pé é o desfazer da desmama. A regra nova não o segura, e a categoria volta sozinha
     * ao que era (bezerra). O parto dela é de ANTES do dia da desmama (o dado antigo): o `FatoQueSegura` já segura quando o parto é do
     * dia da desmama em diante (o teste seguinte), e isso não muda.
     */
    public function test_desfazer_a_desmama_de_uma_novilha_que_ja_pariu_passa_e_ela_volta_a_bezerra(): void
    {
        $novilha = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900), 'tipo_origem' => 'nascido_na_fazenda']);
        $this->parto($novilha, 300);   // dado antigo: pariu como bezerra, antes da regra
        $desmama = app(DesmamaService::class)->registrar($this->usuarioId, $this->fazenda, [$novilha->id], $this->dia(200), $this->chave());
        $this->assertSame('jovem', DB::table('animais')->where('id', $novilha->id)->value('categoria'));

        $r = app(DesfazerDesmamaService::class)->desfazer($this->usuarioId, $this->fazenda, $desmama['desmama']->id, $this->chave());

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertSame('bezerro', DB::table('animais')->where('id', $novilha->id)->value('categoria'), 'ela volta a bezerra');
        $this->assertSame([$this->dia(300)], $this->partosDe($novilha), 'o parto dela continua');
    }

    public function test_o_parto_da_novilha_depois_da_desmama_segura_o_desfazer_da_desmama_como_ja_segurava(): void
    {
        $novilha = $this->animalNaOrigem(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900), 'tipo_origem' => 'nascido_na_fazenda']);
        $desmama = app(DesmamaService::class)->registrar($this->usuarioId, $this->fazenda, [$novilha->id], $this->dia(300), $this->chave());
        $this->parto($novilha, 100);   // pariu já como novilha

        try {
            app(DesfazerDesmamaService::class)->desfazer($this->usuarioId, $this->fazenda, $desmama['desmama']->id, $this->chave());
            $this->fail('o fato do parto segura o desfazer');
        } catch (DomainException $e) {
            $this->assertSame("Não dá para desfazer: a novilha nº {$novilha->id} teve um parto em {$this->br($this->dia(100))}. Desfaça o nascimento antes.", $e->getMessage());
        }
        $this->assertSame('jovem', DB::table('animais')->where('id', $novilha->id)->value('categoria'));
    }
}
