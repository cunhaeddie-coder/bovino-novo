<?php

namespace Tests\Feature\VerticalNascimento;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\FichaDoAnimal;
use App\Services\NascimentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Item do parto (IPA-A1, DPA1, DPA4, DPA5; INV-073): o intervalo entre dois partos da mesma mãe no Nascimento. Escrito antes do
 * código, tem de falhar no código de hoje. Com `d` os dias entre o parto lançado e o parto mais perto da mesma mãe:
 *  - `d = 0`: a F3 (o parto já existe); `0 < d < 240`: a F1 (com a F2 se `d <= 2`);
 *  - `240 <= d < 330`: a pergunta (422 com `codigo` e `pergunta.parto_vizinho`), a menos que o pedido traga `confirma_intervalo_com`;
 *  - `d >= 330`: passa.
 * Os dias são relativos ao "hoje da fazenda" e os pesos são diferentes entre si (R3).
 */
class IntervaloEntrePartosTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private const FIM_DA_F1 = 'Entre dois partos da mesma vaca, passam pelo menos 8 meses.';

    private int $chaves = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function vaca(array $extra = []): Animal
    {
        return $this->animal($extra + ['raca' => 'Nelore']);
    }

    /** Um parto já registrado da mãe (hoje, e depois da regra nova, sempre longe dos outros), pelo serviço. */
    private function semear(Animal $mae, string $dia, array $filhote = []): array
    {
        return app(NascimentoService::class)->registrar(
            $this->bruno, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'macho', 'peso_nascimento' => 30.5] + $filhote], $dia, 'semente-'.(++$this->chaves)
        );
    }

    /** O pedido do Nascimento um a um, pela API. */
    private function lancar(Animal $mae, string $dia, ?string $chave = null, array $extra = [], array $filhote = []): TestResponse
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/nascimentos', [
            'fazenda_id' => $this->fazenda, 'modo' => 'um_a_um', 'data' => $dia,
            'chave_idempotencia' => $chave ?? 'lanca-'.(++$this->chaves),
            'filhotes' => [['mae_id' => $mae->id, 'sexo' => 'femea', 'peso_nascimento' => 28.5] + $filhote],
        ] + $extra);
    }

    private function f1(Animal $mae, string $diaDoOutro, bool $f2 = false): string
    {
        $rotulo = $mae->categoria === 'jovem' ? 'A novilha' : 'A vaca';
        $frase = "{$rotulo} nº {$mae->id} pariu em {$this->br($diaDoOutro)}. ".self::FIM_DA_F1;

        return $f2 ? $frase." Se este bezerro é do parto de {$this->br($diaDoOutro)}, desfaça esse nascimento e registre de novo, com todos." : $frase;
    }

    private function f4(Animal $mae, string $diaDoOutro, int $meses, string $lado): string
    {
        return "A vaca nº {$mae->id} pariu em {$this->br($diaDoOutro)}, só {$meses} meses {$lado}. Confirma este parto?";
    }

    private function recusaDoNascimento(TestResponse $r, string $frase): void
    {
        $r->assertStatus(422);
        $this->assertSame($frase, $r->json('mensagem'));
        $this->assertNull($r->json('codigo'), 'a recusa não é pergunta');
    }

    // ---- o mesmo dia (PA2 = B, F3) ---------------------------------------------------------

    public function test_o_mesmo_dia_com_outra_chave_e_recusado_e_nada_e_gravado(): void
    {
        $vaca = $this->vaca();
        $dia = $this->dia(-90);
        $this->semear($vaca, $dia);
        $antes = $this->retrato();

        $r = $this->lancar($vaca, $dia, 'outro-bezerro');

        $this->recusaDoNascimento($r, "A vaca nº {$vaca->id} já tem um parto em {$this->br($dia)}. Para acrescentar um bezerro, desfaça esse nascimento e registre de novo, com todos.");
        $this->assertSame($antes, $this->retrato(), 'nem animal, nem linha, nem evento');
    }

    public function test_o_mesmo_dia_com_o_parto_so_de_nascido_morto_tambem_e_recusado(): void
    {
        $vaca = $this->vaca();
        $dia = $this->dia(-60);
        $this->semear($vaca, $dia, ['nasceu_morto' => true]);

        $r = $this->lancar($vaca, $dia);

        $this->recusaDoNascimento($r, "A vaca nº {$vaca->id} já tem um parto em {$this->br($dia)}. Para acrescentar um bezerro, desfaça esse nascimento e registre de novo, com todos.");
    }

    // ---- a recusa de 1 a 239 dias (PA6, F1 e F2) -------------------------------------------

    /** @return array<string, array{int, string}> */
    public static function recusas(): array
    {
        $casos = [];
        foreach ([1, 2, 3, 100, 239] as $d) {
            foreach (['antes', 'depois'] as $lado) {
                $casos["{$d} dias, o outro parto {$lado}"] = [$d, $lado];
            }
        }

        return $casos;
    }

    #[DataProvider('recusas')]
    public function test_menos_de_240_dias_e_recusado_com_a_f1_e_a_f2_so_ate_2_dias(int $d, string $lado): void
    {
        $vaca = $this->vaca();
        // O outro parto fica `d` dias antes do lançado ("antes") ou `d` dias depois dele ("depois").
        $lancado = $this->dia($lado === 'antes' ? -150 : -400);
        $outro = $this->dia($lado === 'antes' ? -150 - $d : -400 + $d);
        $this->semear($vaca, $outro);
        $antes = $this->retrato();

        $r = $this->lancar($vaca, $lancado);

        $this->recusaDoNascimento($r, $this->f1($vaca, $outro, $d <= 2));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_f1_com_a_novilha_so_muda_o_comeco(): void
    {
        $novilha = $this->vaca(['categoria' => 'jovem']);
        $outro = $this->dia(-180);
        $this->semear($novilha, $outro);

        $r = $this->lancar($novilha, $this->dia(-80));

        $this->recusaDoNascimento($r, "A novilha nº {$novilha->id} pariu em {$this->br($outro)}. Entre dois partos da mesma vaca, passam pelo menos 8 meses.");
    }

    // ---- a pergunta de 240 a 329 dias (PA6, F4, DPA4) --------------------------------------

    /** @return array<string, array{int, string, int}> */
    public static function perguntas(): array
    {
        return [
            '240 dias, o outro parto antes' => [240, 'antes', 8],
            '284 dias, o outro parto depois' => [284, 'depois', 9],
            '309 dias, o outro parto antes' => [309, 'antes', 10],
            '329 dias, o outro parto antes' => [329, 'antes', 10],
            '329 dias, o outro parto depois' => [329, 'depois', 10],
        ];
    }

    #[DataProvider('perguntas')]
    public function test_de_240_a_329_dias_a_api_pergunta_e_nao_grava_nada(int $d, string $lado, int $meses): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia($lado === 'antes' ? -100 : -500);
        $outro = $this->dia($lado === 'antes' ? -100 - $d : -500 + $d);
        $this->semear($vaca, $outro);
        $antes = $this->retrato();

        $r = $this->lancar($vaca, $lancado);

        $r->assertStatus(422);
        $this->assertSame($this->f4($vaca, $outro, $meses, $lado), $r->json('mensagem'));
        $this->assertSame('parto_pede_confirmacao', $r->json('codigo'));
        $this->assertSame(['parto_vizinho' => $outro], $r->json('pergunta'));
        $this->assertSame($antes, $this->retrato(), 'a pergunta não grava nada, nem o evento');
    }

    public function test_330_dias_passa_sem_pergunta(): void
    {
        $vaca = $this->vaca();
        $this->semear($vaca, $this->dia(-430));

        $this->lancar($vaca, $this->dia(-100))->assertCreated();

        $this->assertSame(2, DB::table('nascimentos')->where('mae_id', $vaca->id)->count());
    }

    public function test_depois_de_um_ano_passa(): void
    {
        $vaca = $this->vaca();
        $this->semear($vaca, $this->dia(-600));

        $this->lancar($vaca, $this->dia(-40))->assertCreated();
    }

    // ---- o parto citado: o mais perto, e no empate o mais antigo (DPA1) --------------------

    public function test_o_parto_citado_e_o_mais_perto_dos_dois_lados(): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia(-300);
        $antes = $this->dia(-550); // 250 dias antes
        $depois = $this->dia(-200); // 100 dias depois: o mais perto
        $this->semear($vaca, $antes);
        $this->semear($vaca, $depois);

        $r = $this->lancar($vaca, $lancado);

        $this->recusaDoNascimento($r, $this->f1($vaca, $depois));
    }

    public function test_o_parto_mais_perto_pode_ser_o_da_pergunta_com_o_outro_lado_mais_longe(): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia(-300);
        $this->semear($vaca, $this->dia(-640)); // 340 dias antes: passa
        $perto = $this->dia(-20); // 280 dias depois
        $this->semear($vaca, $perto);

        $r = $this->lancar($vaca, $lancado);

        $this->assertSame('parto_pede_confirmacao', $r->json('codigo'));
        $this->assertSame(['parto_vizinho' => $perto], $r->json('pergunta'));
        $this->assertSame($this->f4($vaca, $perto, 9, 'depois'), $r->json('mensagem'));
    }

    public function test_no_empate_o_parto_citado_e_o_mais_antigo(): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia(-300);
        $antigo = $this->dia(-500); // 200 dias antes
        $novo = $this->dia(-100); // 200 dias depois
        $this->semear($vaca, $antigo);
        $this->semear($vaca, $novo);

        $r = $this->lancar($vaca, $lancado);

        $this->recusaDoNascimento($r, $this->f1($vaca, $antigo));
    }

    // ---- a confirmação (DPA4, DPA5) --------------------------------------------------------

    public function test_com_o_dia_certo_o_parto_grava_com_o_prematuro_e_a_confirmacao_no_evento(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-400);
        $dia = $this->dia(-100); // 300 dias depois
        $this->semear($vaca, $outro);
        $this->lancar($vaca, $dia, 'parto-confirmado')->assertStatus(422);

        $r = $this->lancar($vaca, $dia, 'parto-confirmado', ['confirma_intervalo_com' => $outro, 'prematuro' => true]);

        $r->assertCreated();
        $linha = DB::table('nascimentos')->where('id', $r->json('nascimento.id'))->first();
        $this->assertEquals(1, $linha->prematuro);
        $this->assertSame($dia, $this->diaDe($linha->data_nascimento));
        $evento = $this->eventos('nascimento_registrado')->last();
        $this->assertTrue($evento->payload['prematuro']);
        $this->assertSame($outro, $evento->payload['intervalo_confirmado']);
        $this->assertSame(2, DB::table('nascimentos')->where('mae_id', $vaca->id)->count());
    }

    public function test_sem_a_caixa_o_parto_confirmado_grava_prematuro_falso(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-450);
        $this->semear($vaca, $outro);

        $r = $this->lancar($vaca, $this->dia(-150), null, ['confirma_intervalo_com' => $outro]);

        $r->assertCreated();
        $this->assertEquals(0, DB::table('nascimentos')->where('id', $r->json('nascimento.id'))->value('prematuro'));
        $evento = $this->eventos('nascimento_registrado')->last();
        $this->assertFalse($evento->payload['prematuro']);
        $this->assertSame($outro, $evento->payload['intervalo_confirmado']);
    }

    public function test_o_parto_sem_conflito_grava_com_prematuro_falso_e_sem_confirmacao_no_evento(): void
    {
        $vaca = $this->vaca();

        $r = $this->lancar($vaca, $this->dia(-77));

        $r->assertCreated();
        $this->assertEquals(0, DB::table('nascimentos')->where('id', $r->json('nascimento.id'))->value('prematuro'));
        $evento = $this->eventos('nascimento_registrado')->sole();
        $this->assertFalse($evento->payload['prematuro']);
        $this->assertArrayHasKey('intervalo_confirmado', $evento->payload);
        $this->assertNull($evento->payload['intervalo_confirmado']);
    }

    public function test_o_prematuro_sem_a_pergunta_tambem_grava(): void
    {
        $vaca = $this->vaca();

        $r = $this->lancar($vaca, $this->dia(-66), null, ['prematuro' => true]);

        $r->assertCreated();
        $this->assertEquals(1, DB::table('nascimentos')->where('id', $r->json('nascimento.id'))->value('prematuro'));
    }

    public function test_um_parto_mais_perto_que_apareceu_depois_da_pergunta_pergunta_de_novo_com_o_novo(): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia(-300);
        $primeiro = $this->dia(-620); // 320 dias antes
        $this->semear($vaca, $primeiro);
        $this->lancar($vaca, $lancado, 'parto-x')->assertStatus(422)->assertJsonPath('pergunta.parto_vizinho', $primeiro);

        $novo = $this->dia(-50); // 250 dias depois: passou a ser o mais perto
        $this->semear($vaca, $novo);
        $antes = $this->retrato();

        $r = $this->lancar($vaca, $lancado, 'parto-x', ['confirma_intervalo_com' => $primeiro]);

        $r->assertStatus(422);
        $this->assertSame('parto_pede_confirmacao', $r->json('codigo'));
        $this->assertSame(['parto_vizinho' => $novo], $r->json('pergunta'));
        $this->assertSame($antes, $this->retrato());

        $this->lancar($vaca, $lancado, 'parto-x', ['confirma_intervalo_com' => $novo])->assertCreated();
    }

    public function test_a_confirmacao_vale_para_o_parto_inteiro_com_outro_parto_na_faixa_do_outro_lado(): void
    {
        $vaca = $this->vaca();
        $lancado = $this->dia(-300);
        $antigo = $this->dia(-590); // 290 dias antes: o mais perto, mais antigo no empate
        $this->semear($vaca, $antigo);
        $this->semear($vaca, $this->dia(-10)); // 290 dias depois

        $this->lancar($vaca, $lancado, 'parto-y', ['confirma_intervalo_com' => $antigo])->assertCreated();
    }

    public function test_a_confirmacao_nunca_vale_contra_uma_recusa(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-200);
        $this->semear($vaca, $outro);
        $antes = $this->retrato();

        $r = $this->lancar($vaca, $this->dia(-100), null, ['confirma_intervalo_com' => $outro, 'prematuro' => true]);

        $this->recusaDoNascimento($r, $this->f1($vaca, $outro));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_confirmacao_com_outro_dia_nao_vale(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-400);
        $this->semear($vaca, $outro);

        $r = $this->lancar($vaca, $this->dia(-100), null, ['confirma_intervalo_com' => $this->dia(-399)]);

        $r->assertStatus(422);
        $this->assertSame('parto_pede_confirmacao', $r->json('codigo'));
        $this->assertSame(['parto_vizinho' => $outro], $r->json('pergunta'));
    }

    public function test_o_reenvio_com_a_mesma_chave_depois_de_gravar_devolve_o_mesmo_nascimento(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-400);
        $dia = $this->dia(-100);
        $this->semear($vaca, $outro);
        $primeiro = $this->lancar($vaca, $dia, 'parto-z', ['confirma_intervalo_com' => $outro, 'prematuro' => true]);
        $primeiro->assertCreated();
        $antes = $this->retrato();

        $segundo = $this->lancar($vaca, $dia, 'parto-z', ['confirma_intervalo_com' => $outro, 'prematuro' => true]);

        $segundo->assertOk();
        $this->assertTrue($segundo->json('reenvio_detectado'));
        $this->assertSame($primeiro->json('nascimento.id'), $segundo->json('nascimento.id'));
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_pergunta_deixa_a_chave_livre_para_o_reenvio(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-400);
        $dia = $this->dia(-100);
        $this->semear($vaca, $outro);

        $this->lancar($vaca, $dia, 'mesma-chave')->assertStatus(422);
        $this->assertSame(0, DB::table('nascimentos')->where('chave_idempotencia', 'mesma-chave')->count());

        $this->lancar($vaca, $dia, 'mesma-chave', ['confirma_intervalo_com' => $outro])->assertCreated();
    }

    // ---- o que conta como parto (DPA3) -----------------------------------------------------

    public function test_o_nascido_morto_conta_como_parto(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-200);
        $this->semear($vaca, $outro, ['nasceu_morto' => true]);

        $this->recusaDoNascimento($this->lancar($vaca, $this->dia(-100)), $this->f1($vaca, $outro));
    }

    public function test_o_bezerro_vivo_conta_pela_mae_de_hoje_dele(): void
    {
        $vaca = $this->vaca();
        $outra = $this->vaca();
        $outro = $this->dia(-200);
        $semente = $this->semear($vaca, $outro);
        // A correção da mãe mudou só `animais.mae_id` (a linha de `nascimentos` não muda, INV-026): o parto é da outra agora.
        DB::table('animais')->where('id', $semente['nascimento']->animal_ids[0])->update(['mae_id' => $outra->id]);

        $this->lancar($vaca, $this->dia(-100))->assertCreated();
        $this->recusaDoNascimento($this->lancar($outra, $this->dia(-90)), $this->f1($outra, $outro));
    }

    public function test_o_bezerro_vendido_e_o_morto_continuam_contando(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-300);
        $semente = $this->semear($vaca, $outro);
        $id = $semente['nascimento']->animal_ids[0];

        DB::table('animais')->where('id', $id)->update(['status' => 'vendido', 'data_saida' => $this->dia(-250)]);
        $this->recusaDoNascimento($this->lancar($vaca, $this->dia(-200)), $this->f1($vaca, $outro));

        DB::table('animais')->where('id', $id)->update(['status' => 'morto', 'data_saida' => $this->dia(-240)]);
        $this->recusaDoNascimento($this->lancar($vaca, $this->dia(-150)), $this->f1($vaca, $outro));
    }

    public function test_o_parto_desfeito_nao_conta(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-200);
        $semente = $this->semear($vaca, $outro);
        app(DesfazerNascimentoService::class)->desfazer($this->bruno, $this->fazenda, $semente['nascimento']->id, 'desfaz-semente', null);

        $this->lancar($vaca, $this->dia(-100))->assertCreated();
    }

    public function test_desfazer_e_lancar_de_novo_no_mesmo_dia_com_todos_passa(): void
    {
        $vaca = $this->vaca();
        $dia = $this->dia(-120);
        $semente = $this->semear($vaca, $dia);
        app(DesfazerNascimentoService::class)->desfazer($this->bruno, $this->fazenda, $semente['nascimento']->id, 'desfaz-gemeo', null);

        $r = app(NascimentoService::class)->registrar($this->bruno, $this->fazenda, [
            ['mae_id' => $vaca->id, 'sexo' => 'macho', 'peso_nascimento' => 29.5],
            ['mae_id' => $vaca->id, 'sexo' => 'femea', 'peso_nascimento' => 31.0],
        ], $dia, 'todos-de-novo');

        $this->assertCount(2, $r['nascimento']->animal_ids);
    }

    public function test_a_cria_transferida_conta_pelo_dia_da_raiz(): void
    {
        $vaca = $this->vaca();
        $outra = Fazenda::create(['nome' => 'Fazenda Origem'])->id;
        $nasceu = $this->dia(-200);
        $raiz = Animal::create([
            'fazenda_id' => $outra, 'custo_aquisicao' => 1111, 'status' => 'transferido', 'sexo' => 'femea', 'categoria' => 'bezerro',
            'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $nasceu,
        ]);
        // Chegou aqui 90 dias depois do parto: o `data_entrada` é o da transferência, o parto é o da raiz.
        $cria = Animal::create([
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 1222, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'bezerro',
            'tipo_origem' => 'nascido_na_fazenda', 'mae_id' => $vaca->id, 'data_entrada' => $this->dia(-110),
        ]);
        $transferencia = DB::table('transferencias_fazenda')->insertGetId([
            'fazenda_origem_id' => $outra, 'fazenda_destino_id' => $this->fazenda, 'chave_idempotencia' => 't-parto',
            'data_transferencia' => $this->dia(-110).' 12:00:00', 'data' => $this->dia(-110), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transferencia_animal')->insert([
            'transferencia_id' => $transferencia, 'animal_origem_id' => $raiz->id, 'animal_destino_id' => $cria->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 150 dias do dia da raiz (recusa); a conta pelo `data_entrada` (60 dias) daria outra frase com outro dia.
        $this->recusaDoNascimento($this->lancar($vaca, $this->dia(-50)), $this->f1($vaca, $nasceu));
    }

    public function test_o_bezerro_comprado_com_a_mae_nao_conta_como_parto(): void
    {
        $vaca = $this->vaca();
        $this->animal([
            'categoria' => 'bezerro', 'tipo_origem' => 'comprado', 'mae_id' => $vaca->id, 'data_entrada' => $this->dia(-100),
            'custo_aquisicao' => 777,
        ]);

        $this->lancar($vaca, $this->dia(-90))->assertCreated();
    }

    public function test_os_partos_de_outra_fazenda_nao_aparecem(): void
    {
        $vaca = $this->vaca();
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $dia = $this->dia(-100);
        Animal::create([
            'fazenda_id' => $outra, 'custo_aquisicao' => 555, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'bezerro',
            'tipo_origem' => 'nascido_na_fazenda', 'mae_id' => $vaca->id, 'data_entrada' => $this->dia(-150),
        ]);
        DB::table('nascimentos')->insert([
            'fazenda_id' => $outra, 'mae_id' => $vaca->id, 'animal_ids' => '[]', 'mortos' => 1, 'modo' => 'um_a_um',
            'data_nascimento' => $this->dia(-120), 'chave_idempotencia' => 'alheio', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->lancar($vaca, $dia)->assertCreated();
    }

    // ---- o vários e os campos --------------------------------------------------------------

    public function test_o_varios_nao_confere_nada(): void
    {
        $vaca = $this->vaca();
        $dia = $this->dia(-100);
        $this->semear($vaca, $dia);

        $r = app(NascimentoService::class)->registrarVarios($this->bruno, $this->fazenda, $dia, 2, 1, 'Girolando', null, 'varios-no-mesmo-dia');

        $this->assertCount(3, $r['nascimento']->animal_ids);
    }

    public function test_o_prematuro_no_varios_e_campo_desconhecido(): void
    {
        $antes = $this->retrato();

        $r = $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/nascimentos', [
            'fazenda_id' => $this->fazenda, 'modo' => 'varios', 'data' => $this->dia(-5), 'chave_idempotencia' => 'varios-prematuro',
            'machos' => 2, 'femeas' => 1, 'prematuro' => true,
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors(['prematuro']);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_confirmacao_no_varios_tambem_e_campo_desconhecido(): void
    {
        $r = $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/nascimentos', [
            'fazenda_id' => $this->fazenda, 'modo' => 'varios', 'data' => $this->dia(-5), 'chave_idempotencia' => 'varios-confirma',
            'machos' => 1, 'femeas' => 1, 'confirma_intervalo_com' => $this->dia(-300),
        ]);

        $r->assertStatus(422)->assertJsonValidationErrors(['confirma_intervalo_com']);
    }

    public function test_o_prematuro_tem_de_ser_booleano(): void
    {
        $vaca = $this->vaca();

        $this->lancar($vaca, $this->dia(-5), null, ['prematuro' => 'talvez'])->assertStatus(422)->assertJsonValidationErrors(['prematuro']);
    }

    public function test_a_confirmacao_tem_de_ser_um_dia(): void
    {
        $vaca = $this->vaca();

        $this->lancar($vaca, $this->dia(-5), null, ['confirma_intervalo_com' => 'ontem'])->assertStatus(422)->assertJsonValidationErrors(['confirma_intervalo_com']);
    }

    // ---- a ficha (DPA5) --------------------------------------------------------------------

    public function test_o_item_do_parto_da_ficha_traz_o_prematuro(): void
    {
        $vaca = $this->vaca();
        $outro = $this->dia(-400);
        $this->semear($vaca, $outro);
        $this->lancar($vaca, $this->dia(-100), null, ['confirma_intervalo_com' => $outro, 'prematuro' => true])->assertCreated();

        $partos = collect(app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $vaca->id)['historico'])->where('tipo', 'parto')->sortBy('data')->values();

        $this->assertCount(2, $partos);
        $this->assertArrayHasKey('prematuro', $partos[0]);
        $this->assertFalse($partos[0]['prematuro']);
        $this->assertTrue($partos[1]['prematuro']);
    }
}
