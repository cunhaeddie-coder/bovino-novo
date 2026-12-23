<?php

namespace Tests\Feature\VerticalNascimento;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Fazenda;
use App\Models\Nascimento;
use App\Services\ConfirmacaoPrenhezService;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\DesmamaService;
use App\Services\FichaDoAnimal;
use App\Services\NascimentoService;
use App\Services\PesagemService;
use App\Support\RotuloDoAnimal;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB1, desenho 5, DE4, DE5, DE6): o nascimento pela tela e o desfazer dele. Escrito antes do código
 * (E4-A2.01), tem de falhar no código de hoje.
 *
 * Contrato escolhido para o serviço (a E4-A2.06 segue):
 *  - `NascimentoService::registrar($usuarioId, $fazendaId, array $filhotes, string $dia, string $chave)`, o dia em AAAA-MM-DD;
 *    cada filhote: `mae_id`?, `sexo` (macho|femea), `raca`?, `peso_nascimento`?, `nome`?, `identificacao`?, `nasceu_morto`?.
 *    Gêmeos são dois filhotes da mesma mãe. Devolve `reenvio_detectado` e `nascimento`.
 *  - `NascimentoService::registrarVarios($usuarioId, $fazendaId, string $dia, int $machos, int $femeas, ?string $raca, ?int $piqueteId, string $chave)`.
 *  - `DesfazerNascimentoService::desfazer($usuarioId, $fazendaId, $nascimentoId, $chave, ?$motivo)`, no molde do `DesfazerCompraService`.
 *
 * O bezerro nasce "bezerro" (macho) ou "bezerra" (fêmea) com a categoria `bezerro`, no piquete da mãe, com a raça dela (ou a que
 * se disser), custo zero, `data_entrada` no dia do parto. Valores e pesos diferentes entre si (R3).
 */
class NascimentoPelaTelaTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private NascimentoService $nascimentos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        $this->nascimentos = app(NascimentoService::class);
    }

    private function vaca(array $extra = []): Animal
    {
        return $this->animal($extra + ['raca' => 'Nelore', 'nome' => 'Estrela']);
    }

    /** @return array{reenvio_detectado: bool, nascimento: Nascimento} */
    private function parir(array $filhotes, ?string $dia = null, string $chave = 'nasc-1'): array
    {
        return $this->nascimentos->registrar($this->bruno, $this->fazenda, $filhotes, $dia ?? $this->hoje(), $chave);
    }

    // ---- um a um, com a mãe ----------------------------------------------------------------

    public function test_um_a_um_com_a_mae_herda_a_raca_e_o_piquete_e_nasce_bezerro(): void
    {
        $maternidade = $this->piquete('Maternidade');
        $vaca = $this->vaca(['piquete_id' => $maternidade]);
        $dia = $this->dia(-2);
        $antes = $this->retrato();

        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'femea', 'peso_nascimento' => 31.5]], $dia);

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertCount(1, $r['nascimento']->animal_ids);
        $bezerra = DB::table('animais')->where('id', $r['nascimento']->animal_ids[0])->first();
        $this->assertSame('ativo', $bezerra->status);
        $this->assertSame('femea', $bezerra->sexo);
        $this->assertSame('bezerro', $bezerra->categoria);
        $this->assertSame('Nelore', $bezerra->raca, 'vem a raça da mãe');
        $this->assertSame($maternidade, (int) $bezerra->piquete_id, 'vai para o piquete da mãe');
        $this->assertSame($vaca->id, (int) $bezerra->mae_id);
        $this->assertSame('nascido_na_fazenda', $bezerra->tipo_origem);
        $this->assertEquals(0, $bezerra->custo_aquisicao);
        $this->assertEquals(0, $bezerra->custo_e_estimativa);
        $this->assertEquals(31.5, $bezerra->peso_nascimento);
        $this->assertNull($bezerra->lote_id);
        $this->assertSame($dia, $this->diaDe($bezerra->data_entrada), 'chega à fazenda no dia do parto');

        $linha = DB::table('nascimentos')->where('id', $r['nascimento']->id)->first();
        $this->assertSame($vaca->id, (int) $linha->mae_id);
        $this->assertEquals(0, $linha->mortos);
        $this->assertSame($dia, $this->diaDe($linha->data_nascimento));

        $evento = $this->eventos('nascimento_registrado')->sole();
        $this->assertSame($this->bruno, (int) $evento->usuario_id);
        $this->assertSame($r['nascimento']->animal_ids, $evento->payload['animal_ids']);

        $depois = $this->retrato();
        $this->assertSame($antes['animais'] + 1, $depois['animais']);
        $this->assertSame($antes['nascimentos'] + 1, $depois['nascimentos']);
        $this->assertSame($antes['eventos_dominio'] + 1, $depois['eventos_dominio']);
        $this->assertSame('adulto', Animal::find($vaca->id)->categoria, 'a mãe não muda');
    }

    public function test_a_raca_do_bezerro_pode_ser_diferente_da_da_mae(): void
    {
        $vaca = $this->vaca();

        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho', 'raca' => 'Girolando', 'nome' => 'Tufão', 'identificacao' => '4471']]);

        $bezerro = Animal::findOrFail($r['nascimento']->animal_ids[0]);
        $this->assertSame('Girolando', $bezerro->raca);
        $this->assertSame('Tufão', $bezerro->nome);
        $this->assertSame('4471', DB::table('animais')->where('id', $bezerro->id)->value('identificacao'));
        $this->assertSame('Nelore', Animal::find($vaca->id)->raca);
    }

    public function test_gemeos_sao_dois_animais_de_uma_mae_no_mesmo_nascimento(): void
    {
        $paiol = $this->piquete('Paiol');
        $vaca = $this->vaca(['piquete_id' => $paiol]);

        $r = $this->parir([
            ['mae_id' => $vaca->id, 'sexo' => 'macho', 'peso_nascimento' => 29.0, 'identificacao' => '801'],
            ['mae_id' => $vaca->id, 'sexo' => 'femea', 'peso_nascimento' => 33.5, 'identificacao' => '802'],
        ]);

        $this->assertCount(2, $r['nascimento']->animal_ids);
        $this->assertSame(1, DB::table('nascimentos')->count());
        $filhotes = DB::table('animais')->whereIn('id', $r['nascimento']->animal_ids)->orderBy('id')->get();
        $this->assertSame(['macho', 'femea'], $filhotes->pluck('sexo')->all());
        $this->assertEquals([29.0, 33.5], $filhotes->pluck('peso_nascimento')->map(fn ($p) => (float) $p)->all());
        $this->assertSame(['801', '802'], $filhotes->pluck('identificacao')->all());
        $this->assertSame([$paiol, $paiol], $filhotes->pluck('piquete_id')->map(fn ($p) => (int) $p)->all());
        $this->assertSame([$vaca->id, $vaca->id], $filhotes->pluck('mae_id')->map(fn ($p) => (int) $p)->all());
        $this->assertCount(1, $this->eventos('nascimento_registrado'));
    }

    /** LC2.7: o parto previsto sai da lista pelo campo `parto_registrado_em` de `GET /api/confirmacoes-prenhez`. */
    public function test_o_parto_previsto_da_mae_sai_da_lista(): void
    {
        $vaca = $this->vaca();
        app(ConfirmacaoPrenhezService::class)->registrar($this->bruno, $this->fazenda, $vaca->id, 'positivo', 'toque', $this->dia(-30), 'prenhez-1');
        $this->assertNull($this->partoRegistradoEm($vaca->id), 'antes: o parto está previsto');

        $this->parir([['mae_id' => $vaca->id, 'sexo' => 'femea']], $this->dia(-1));

        $this->assertSame($this->dia(-1), $this->partoRegistradoEm($vaca->id));
    }

    private function partoRegistradoEm(int $vaca): ?string
    {
        $lista = $this->withHeader('Authorization', "Bearer {$this->token}")->getJson("/api/confirmacoes-prenhez?fazenda_id={$this->fazenda}")->assertOk()->json('confirmacoes');
        $item = collect($lista)->firstWhere('vaca_id', $vaca);
        $this->assertNotNull($item);
        $this->assertArrayHasKey('parto_registrado_em', $item);

        return $item['parto_registrado_em'];
    }

    // ---- o nascido morto -------------------------------------------------------------------

    /** LC2.8: a ficha da mãe guarda o `parto` com `{data, nascimento_id, filhotes, mortos, nasceu_morto}`. */
    public function test_o_nascido_morto_nao_cria_animal_e_fica_no_historico_da_mae(): void
    {
        $vaca = $this->vaca();
        $antes = $this->retrato();
        $dia = $this->dia(-3);

        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho', 'nasceu_morto' => true]], $dia);

        $this->assertSame([], $r['nascimento']->animal_ids);
        $this->assertSame($antes['animais'], $this->retrato()['animais'], 'nenhum animal nasce');
        $linha = DB::table('nascimentos')->where('id', $r['nascimento']->id)->first();
        $this->assertEquals(1, $linha->mortos);
        $this->assertSame($vaca->id, (int) $linha->mae_id);
        $this->assertCount(1, $this->eventos('nascimento_registrado'));

        $historico = app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $vaca->id)['historico'];
        $parto = collect($historico)->firstWhere('tipo', 'parto');
        $this->assertNotNull($parto, 'a ficha da mãe guarda o parto');
        $this->assertTrue($parto['nasceu_morto']);
        $this->assertSame(1, $parto['mortos']);
        $this->assertSame([], $parto['filhotes']);
        $this->assertSame($r['nascimento']->id, $parto['nascimento_id']);
        $this->assertSame($dia, $parto['data']);
    }

    /** LC2.8: gêmeos com um morto são um nascimento com um animal e `mortos = 1`; o morto não guarda sexo nem raça. */
    public function test_gemeos_com_um_morto_e_um_nascimento_com_um_animal_e_um_morto(): void
    {
        $vaca = $this->vaca();
        $dia = $this->dia(-2);
        $antes = $this->retrato();

        $r = $this->parir([
            ['mae_id' => $vaca->id, 'sexo' => 'femea', 'peso_nascimento' => 28.5, 'identificacao' => '910'],
            ['mae_id' => $vaca->id, 'nasceu_morto' => true],
        ], $dia);

        $this->assertCount(1, $r['nascimento']->animal_ids, 'só o vivo vira animal');
        $this->assertSame($antes['animais'] + 1, $this->retrato()['animais']);
        $this->assertSame($antes['nascimentos'] + 1, $this->retrato()['nascimentos'], 'um nascimento só');
        $linha = DB::table('nascimentos')->where('id', $r['nascimento']->id)->first();
        $this->assertEquals(1, $linha->mortos);
        $this->assertSame($vaca->id, (int) $linha->mae_id);
        $this->assertSame(1, DB::table('animais')->where('mae_id', $vaca->id)->count());
        $this->assertSame('femea', DB::table('animais')->where('id', $r['nascimento']->animal_ids[0])->value('sexo'));

        $parto = collect(app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $vaca->id)['historico'])->firstWhere('tipo', 'parto');
        $this->assertSame(1, $parto['mortos']);
        $this->assertTrue($parto['nasceu_morto'], 'mortos > 0');
        $this->assertSame($r['nascimento']->animal_ids, $parto['filhotes']);
        $this->assertSame($dia, $parto['data']);

        // controle: os dois vivos não deixam morto nenhum
        $outra = $this->vaca();
        $vivos = $this->parir([['mae_id' => $outra->id, 'sexo' => 'macho'], ['mae_id' => $outra->id, 'sexo' => 'femea']], $dia, 'gemeos-vivos');
        $this->assertEquals(0, DB::table('nascimentos')->where('id', $vivos['nascimento']->id)->value('mortos'));
        $partoVivo = collect(app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $outra->id)['historico'])->firstWhere('tipo', 'parto');
        $this->assertFalse($partoVivo['nasceu_morto']);
    }

    /** LC2.8: sem mãe, o nascido morto não tem onde ficar (a frase da FR1). */
    public function test_o_nascido_morto_sem_a_mae_e_recusado(): void
    {
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([['sexo' => 'macho', 'nasceu_morto' => true]]), 'O bezerro que nasceu morto fica no histórico da mãe: escolha a mãe.');

        $this->assertSame($antes, $this->retrato());
    }

    /** FR2: os gêmeos com a mesma identificação: a frase diz "bezerro" (nunca "filhote"), e nada é gravado. */
    public function test_gemeos_com_a_mesma_identificacao_recusam_com_a_frase_da_fr2(): void
    {
        $vaca = $this->vaca();
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([
            ['mae_id' => $vaca->id, 'sexo' => 'macho', 'identificacao' => '2041'],
            ['mae_id' => $vaca->id, 'sexo' => 'femea', 'identificacao' => '2041'],
        ]), 'A identificação 2041 está em mais de um bezerro.');

        $this->assertSame($antes, $this->retrato());
    }

    /**
     * R3 da prova 33 do laboratório (MySQL): a correção do brinco e o nascimento com o mesmo brinco chegam juntos; as conferências
     * em PHP passam nos dois e quem segura é o UNIQUE. O nascimento que perde recebe a frase do brinco, nunca o erro 500 do banco.
     * Aqui o outro animal ganha o brinco depois da conferência e antes da gravação, e o ganha de novo depois do desfazer da
     * transação (o outro, já gravado em outra conexão, não some com a nossa).
     */
    public function test_o_brinco_tomado_entre_a_conferencia_e_a_gravacao_recusa_com_a_frase_e_o_controle_grava(): void
    {
        $vaca = $this->vaca();
        $outro = $this->animal(['identificacao' => '9001']);
        $tomar = fn () => DB::table('animais')->where('id', $outro->id)->update(['identificacao' => '2041']);
        $primeira = true;
        Animal::creating(function () use (&$primeira, $tomar) {
            if ($primeira) {
                $primeira = false;
                $tomar();
            }
        });
        $voltou = false;
        Event::listen(TransactionRolledBack::class, function () use (&$voltou, $tomar) {
            if (! $voltou) {
                $voltou = true;
                $tomar();
            }
        });
        $antes = $this->retrato();

        $mensagem = $this->recusado(fn () => $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho', 'identificacao' => '2041']], null, 'brinco-perdido'));

        $this->assertSame("O brinco 2041 já é d{$this->rotuloDoOutro($outro)}.", $mensagem);
        $this->assertSame($antes['animais'], $this->retrato()['animais'], 'a recusa não grava nada');

        // o controle: outro brinco, livre, grava
        $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho', 'identificacao' => '2042']], null, 'brinco-livre');
        $this->assertSame($antes['animais'] + 1, $this->retrato()['animais']);
    }

    private function rotuloDoOutro(Animal $animal): string
    {
        return RotuloDoAnimal::de($animal->sexo, $animal->categoria, $animal->id);
    }

    // ---- vários, sem a mãe -----------------------------------------------------------------

    public function test_varios_sem_a_mae_com_o_piquete(): void
    {
        $cria = $this->piquete('Cria do Fundo');
        $dia = $this->dia(-1);

        $r = $this->nascimentos->registrarVarios($this->bruno, $this->fazenda, $dia, 5, 4, 'Nelore', $cria, 'varios-1');

        $this->assertFalse($r['reenvio_detectado']);
        $this->assertCount(9, $r['nascimento']->animal_ids);
        $animais = DB::table('animais')->whereIn('id', $r['nascimento']->animal_ids)->get();
        $this->assertSame(5, $animais->where('sexo', 'macho')->count());
        $this->assertSame(4, $animais->where('sexo', 'femea')->count());
        foreach ($animais as $a) {
            $this->assertSame('bezerro', $a->categoria);
            $this->assertSame('Nelore', $a->raca);
            $this->assertSame($cria, (int) $a->piquete_id);
            $this->assertNull($a->mae_id);
            $this->assertSame('nascido_na_fazenda', $a->tipo_origem);
            $this->assertEquals(0, $a->custo_aquisicao);
            $this->assertSame($dia, $this->diaDe($a->data_entrada));
        }
        $this->assertSame(1, DB::table('nascimentos')->count(), 'uma operação só (INV-010)');
        $this->assertCount(1, $this->eventos('nascimento_registrado'));
    }

    public function test_varios_so_de_femeas_aceita_zero_machos(): void
    {
        $r = $this->nascimentos->registrarVarios($this->bruno, $this->fazenda, $this->hoje(), 0, 3, 'Gir', null, 'varios-2');

        $animais = DB::table('animais')->whereIn('id', $r['nascimento']->animal_ids)->get();
        $this->assertCount(3, $animais);
        $this->assertSame(['femea'], $animais->pluck('sexo')->unique()->all());
        $this->assertSame([null], $animais->pluck('piquete_id')->unique()->all());
    }

    public function test_varios_sem_nenhum_bezerro_e_recusado(): void
    {
        $antes = $this->retrato();

        $this->recusado(fn () => $this->nascimentos->registrarVarios($this->bruno, $this->fazenda, $this->hoje(), 0, 0, 'Nelore', null, 'varios-3'), 'Informe pelo menos um bezerro.');

        $this->assertSame($antes, $this->retrato());
    }

    public function test_varios_com_piquete_de_outra_fazenda_e_recusado_sem_efeito(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheio = $this->piquete('Alheio', $outra);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->nascimentos->registrarVarios($this->bruno, $this->fazenda, $this->hoje(), 2, 1, 'Nelore', $alheio, 'varios-4'));

        $this->assertSame($antes, $this->retrato());
    }

    // ---- a mãe e o dia (INV-072, FD2, DE8) -------------------------------------------------

    /** LC2.10: só fêmea. A mãe a sexar recebe a frase de hoje (LC2.4); a do macho é a frase da FR1. */
    public function test_a_mae_precisa_ser_femea(): void
    {
        $touro = $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);
        $semSexo = $this->animal(['sexo' => 'a_sexar']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([['mae_id' => $touro->id, 'sexo' => 'macho']], null, 'mae-macho'), "O touro nº {$touro->id} não pode ser a mãe: é macho.");
        $this->recusado(fn () => $this->parir([['mae_id' => $semSexo->id, 'sexo' => 'macho']], null, 'mae-a-sexar'), "Informe o sexo do nº {$semSexo->id} em Animais antes.");

        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_mae_de_outra_fazenda_e_recusada(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $alheia = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 1800, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([['mae_id' => $alheia->id, 'sexo' => 'femea']]));

        $this->assertSame($antes, $this->retrato());
    }

    public function test_a_mae_que_ja_saiu_recusa_com_a_frase_da_inv_072_e_o_dia_da_saida_passa(): void
    {
        $vendida = $this->vaca(['status' => 'vendido', 'data_saida' => $this->dia(-4)]);
        // a de antes da saída é outra mãe: dois partos da mesma mãe a menos de 330 dias são recusados (INV-073)
        $outraVendida = $this->vaca(['status' => 'vendido', 'data_saida' => $this->dia(-4)]);
        $antes = $this->retrato();

        $this->recusado(
            fn () => $this->parir([['mae_id' => $vendida->id, 'sexo' => 'femea']], $this->dia(-2), 'depois-da-saida'),
            "A vaca nº {$vendida->id} saiu do rebanho em {$this->br($this->dia(-4))}. A data não pode ser depois disso."
        );
        $this->assertSame($antes, $this->retrato(), 'a recusa não grava nada');

        // controles: o dia da saída e o de antes entram
        $this->parir([['mae_id' => $vendida->id, 'sexo' => 'femea']], $this->dia(-4), 'no-dia-da-saida');
        $this->parir([['mae_id' => $outraVendida->id, 'sexo' => 'macho']], $this->dia(-6), 'antes-da-saida');
        $this->assertSame($antes['animais'] + 2, $this->retrato()['animais']);
    }

    public function test_a_mae_que_chegou_depois_do_parto_recusa_com_a_frase_da_chegada(): void
    {
        $nova = $this->vaca(['data_entrada' => $this->dia(-3)]);

        $this->recusado(
            fn () => $this->parir([['mae_id' => $nova->id, 'sexo' => 'macho']], $this->dia(-5)),
            "A vaca nº {$nova->id} chegou à fazenda em {$this->br($this->dia(-3))}. A data não pode ser antes disso."
        );
    }

    public function test_o_dia_de_amanha_e_recusado(): void
    {
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([['sexo' => 'macho']], $this->dia(1)), 'A data não pode ser depois de hoje.');

        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_filhote_sem_sexo_recusa_com_a_frase_e_nenhum_efeito_parcial(): void
    {
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir([['sexo' => 'macho', 'peso_nascimento' => 30.0], ['peso_nascimento' => 27.0]]), 'Escolha o sexo.');

        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_reenvio_com_a_mesma_chave_nao_cria_outro_bezerro(): void
    {
        $vaca = $this->vaca();
        $primeiro = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho']], null, 'mesma');
        $antes = $this->retrato();

        $segundo = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho']], null, 'mesma');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['nascimento']->id, $segundo['nascimento']->id);
        $this->assertSame($antes, $this->retrato());
    }

    // ---- o desfazer do nascimento ----------------------------------------------------------

    private function desfazer(int $nascimento, string $chave = 'desfaz-1', ?string $motivo = null, ?int $fazenda = null): array
    {
        return app(DesfazerNascimentoService::class)->desfazer($this->bruno, $fazenda ?? $this->fazenda, $nascimento, $chave, $motivo);
    }

    public function test_desfazer_o_nascimento_deixa_os_gemeos_desfeitos_e_o_parto_volta_a_ser_previsto(): void
    {
        $vaca = $this->vaca(['piquete_id' => $this->piquete('Maternidade')]);
        app(ConfirmacaoPrenhezService::class)->registrar($this->bruno, $this->fazenda, $vaca->id, 'positivo', 'toque', $this->dia(-30), 'prenhez-2');
        $r = $this->parir([
            ['mae_id' => $vaca->id, 'sexo' => 'macho', 'peso_nascimento' => 30.5],
            ['mae_id' => $vaca->id, 'sexo' => 'femea', 'peso_nascimento' => 28.0],
        ], $this->dia(-2));
        $antes = $this->retrato();

        $resposta = $this->desfazer($r['nascimento']->id, 'desfaz-gemeos', 'lancei por engano');

        $this->assertFalse($resposta['reenvio_detectado']);
        foreach ($r['nascimento']->animal_ids as $id) {
            $animal = DB::table('animais')->where('id', $id)->first();
            $this->assertSame('desfeito', $animal->status);
            $this->assertSame($this->hoje(), $this->diaDe($animal->data_saida), 'sai no dia do desfazer (DE4)');
        }
        $linha = DB::table('desfazeres')->sole();
        $this->assertSame('nascimento', $linha->tipo);
        $this->assertSame($r['nascimento']->id, (int) $linha->registro_id);
        $this->assertSame(1, (int) $linha->ocorrencia);
        $this->assertSame($this->bruno, (int) $linha->usuario_id);
        $this->assertSame('lancei por engano', $linha->motivo);
        $this->assertSame($this->bruno, (int) $this->eventos('nascimento_desfeito')->sole()->usuario_id);

        $depois = $this->retrato();
        $this->assertSame($antes['desfazeres'] + 1, $depois['desfazeres']);
        $this->assertSame($antes['nascimentos'], $depois['nascimentos'], 'o nascimento não muda (INV-026)');
        $this->assertSame($antes['animais'], $depois['animais']);
        $this->assertNull($this->partoRegistradoEm($vaca->id), 'o parto volta a ser previsto');
        $this->assertSame('adulto', Animal::find($vaca->id)->categoria);
    }

    public function test_o_animal_desfeito_nao_recebe_fato(): void
    {
        $vaca = $this->vaca();
        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'femea']], $this->dia(-2));
        $bezerra = $r['nascimento']->animal_ids[0];
        $this->desfazer($r['nascimento']->id);

        $this->recusado(
            fn () => app(PesagemService::class)->registrar($this->bruno, $this->fazenda, $bezerra, 33.0, $this->hoje(), 'pesa-depois'),
            "A bezerra nº {$bezerra} não está no rebanho: a entrada dela foi desfeita em {$this->br($this->hoje())}."
        );
    }

    public function test_a_pesagem_do_bezerro_segura_o_desfazer_com_a_frase_e_o_fato_de_outro_nao(): void
    {
        $vaca = $this->vaca();
        $outraVaca = $this->vaca(['nome' => 'Mimosa']);
        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'femea']], $this->dia(-4), 'nasc-a');
        $outro = $this->parir([['mae_id' => $outraVaca->id, 'sexo' => 'macho']], $this->dia(-4), 'nasc-b');
        $bezerra = $r['nascimento']->animal_ids[0];
        $pesagem = app(PesagemService::class)->registrar($this->bruno, $this->fazenda, $bezerra, 41.5, $this->dia(-2), 'pesa-1')['pesagem'];
        $antes = $this->retrato();

        try {
            $this->desfazer($r['nascimento']->id);
            $this->fail('a pesagem devia segurar o desfazer');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: a bezerra nº {$bezerra} foi pesada em {$this->br($this->dia(-2))}. Desfaça a pesagem antes.", $e->getMessage());
            $this->assertSame(['tipo' => 'pesagem', 'id' => $pesagem->id, 'animal_id' => $bezerra, 'data' => $this->dia(-2)], $e->fato);
        }
        $this->assertSame($antes, $this->retrato(), 'a recusa não muda nada');

        // controle: o fato do bezerro do outro nascimento não segura este
        $this->desfazer($outro['nascimento']->id, 'desfaz-outro');
        $this->assertSame('ativo', DB::table('animais')->where('id', $bezerra)->value('status'));
    }

    /** LC2.5: o fato `desmama` segura o desfazer do nascimento. */
    public function test_a_desmama_do_bezerro_segura_o_desfazer(): void
    {
        $vaca = $this->vaca();
        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho']], $this->dia(-40));
        app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, $r['nascimento']->animal_ids, $this->dia(-3), 'desmama-1', confirmaCedo: true);

        try {
            $this->desfazer($r['nascimento']->id);
            $this->fail('a desmama devia segurar o desfazer');
        } catch (RecusaPorFato $e) {
            $this->assertSame('desmama', $e->fato['tipo']);
            $this->assertSame($r['nascimento']->animal_ids[0], $e->fato['animal_id']);
        }
    }

    public function test_desfazer_duas_vezes_e_recusado_e_o_reenvio_devolve_o_mesmo(): void
    {
        $r = $this->parir([['sexo' => 'macho']], $this->dia(-1));
        $primeiro = $this->desfazer($r['nascimento']->id, 'mesma-chave');
        $antes = $this->retrato();

        $reenvio = $this->desfazer($r['nascimento']->id, 'mesma-chave');
        $mensagem = $this->recusado(fn () => $this->desfazer($r['nascimento']->id, 'outra-chave'));

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeiro['desfazer']->id, $reenvio['desfazer']->id);
        $this->assertStringContainsString('já foi desfeito', $mensagem);
        $this->assertSame($antes, $this->retrato());
    }

    public function test_o_nascimento_de_outra_fazenda_e_o_que_nao_existe_dao_a_mesma_recusa(): void
    {
        $r = $this->parir([['sexo' => 'femea']]);
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $antes = $this->retrato();

        $daOutra = $this->recusado(fn () => app(DesfazerNascimentoService::class)->desfazer($this->bruno, $outra, $r['nascimento']->id, 'x-1'));
        $inexistente = $this->recusado(fn () => $this->desfazer(987654, 'x-2'));

        $this->assertSame($inexistente, $daOutra);
        $this->assertSame($antes, $this->retrato());
    }

    /** LC2.5 e LC2.7: o nascido morto não tem animal, então nada o segura; desfaz, e a mãe volta a ter o parto previsto. */
    public function test_desfazer_o_nascido_morto_deixa_o_parto_da_ficha_da_mae_como_desfeito(): void
    {
        $vaca = $this->vaca();
        $r = $this->parir([['mae_id' => $vaca->id, 'sexo' => 'macho', 'nasceu_morto' => true]], $this->dia(-2));

        $this->desfazer($r['nascimento']->id);

        $this->assertSame('nascimento', DB::table('desfazeres')->sole()->tipo);
        $historico = app(FichaDoAnimal::class)->de($this->bruno, $this->fazenda, $vaca->id)['historico'];
        // DC1: o parto desfeito continua na ficha, com o dia e quem desfez.
        $parto = collect($historico)->firstWhere('tipo', 'parto');
        $this->assertSame([$this->dia(0), 'Bruno Costa'], [$parto['desfeita']['em'], $parto['desfeita']['por']]);
    }

    public function test_a_confirmacao_de_prenhez_nao_muda_com_o_nascimento(): void
    {
        $vaca = $this->vaca();
        app(ConfirmacaoPrenhezService::class)->registrar($this->bruno, $this->fazenda, $vaca->id, 'positivo', 'ultrassom', $this->dia(-40), 'prenhez-3');
        $antes = ConfirmacaoPrenhez::where('vaca_id', $vaca->id)->first()->getAttributes();

        $this->parir([['mae_id' => $vaca->id, 'sexo' => 'femea']], $this->dia(-1));

        $this->assertSame($antes, ConfirmacaoPrenhez::where('vaca_id', $vaca->id)->first()->getAttributes(), 'o exame é fato e não muda (INV-026)');
    }
}
