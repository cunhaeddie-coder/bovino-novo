<?php

namespace Tests\Feature\VerticalReclassificacao;

use App\Exceptions\RecusaPorFato;
use App\Models\Animal;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Services\Desfazer\DesfazerReclassificacaoService;
use App\Services\DesmamaService;
use App\Services\MorteService;
use App\Services\NascimentoService;
use App\Services\Rebanho\PendenciasDoRebanho;
use App\Services\ReclassificacaoCategoriaService;
use App\Services\ReclassificacaoFinalidadeService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB4, desenho 6, DE5, E4-A1.10b): mudar a categoria e a finalidade com o dia, o valor de antes, o desfazer e a
 * sugestão. Escrito antes do código (E4-A2.02), tem de falhar no código de hoje.
 *
 * Contrato escolhido (a E4-A2.07 segue):
 *  - `ReclassificacaoCategoriaService::registrar(..., string $chave, ?string $dia = null)` e o mesmo na finalidade: o `dia` entra
 *    no fim (o que já existe continua valendo; sem ele, hoje). Grava `data` (o dia) e `antes` (o valor de antes de cada animal).
 *  - `DesfazerReclassificacaoService::desfazer($usuarioId, $fazendaId, string $tipo, $id, $chave, ?$motivo)`, com o `tipo`
 *    `reclassificacao_categoria` ou `reclassificacao_finalidade` (o mesmo nome do `FatoQueSegura` e de `desfazeres`).
 *  - `PendenciasDoRebanho::de(...)['sugestoes']`: lista de `{animal_id, frase}`.
 * Os animais e as finalidades de antes são diferentes entre si (R3).
 */
class ReclassificacaoComDataTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private ReclassificacaoCategoriaService $categorias;

    private ReclassificacaoFinalidadeService $finalidades;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
        $this->categorias = app(ReclassificacaoCategoriaService::class);
        $this->finalidades = app(ReclassificacaoFinalidadeService::class);
    }

    private function garrote(array $extra = []): Animal
    {
        return $this->animal($extra + ['sexo' => 'macho', 'categoria' => 'jovem', 'custo_aquisicao' => 1900]);
    }

    private function mudarCategoria(array $ids, string $nova, ?string $dia = null, string $chave = 'cat-1'): array
    {
        return $this->categorias->registrar($this->bruno, $this->fazenda, $ids, $nova, $chave, $dia);
    }

    private function mudarFinalidade(array $ids, string $nova, ?string $dia = null, string $chave = 'fin-1'): array
    {
        return $this->finalidades->registrar($this->bruno, $this->fazenda, $ids, $nova, $chave, $dia);
    }

    private function animalDb(int $id): object
    {
        return DB::table('animais')->where('id', $id)->first();
    }

    // ---- a categoria, com o dia ------------------------------------------------------------

    public function test_a_categoria_muda_com_o_dia_e_guarda_o_de_antes(): void
    {
        $a = $this->garrote()->id;
        $b = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 1650])->id; // a novilha (LC2.21: o bezerro só sai pela desmama)
        $c = $this->animal(['sexo' => 'femea', 'categoria' => null, 'custo_aquisicao' => 1200])->id;
        $dia = $this->dia(-3);
        $antes = $this->retrato();

        $r = $this->mudarCategoria([$a, $b, $c], 'adulto', $dia);

        $this->assertFalse($r['reenvio_detectado']);
        foreach ([$a, $b, $c] as $id) {
            $this->assertSame('adulto', $this->animalDb($id)->categoria);
        }
        $linha = DB::table('reclassificacoes_categoria')->sole();
        $this->assertSame($dia, $this->diaDe($linha->data));
        $guardado = json_encode(json_decode($linha->antes, true), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('jovem', $guardado, 'o valor de antes de cada animal');
        $this->assertCount(3, json_decode($linha->antes, true), 'um valor de antes por animal, inclusive o sem categoria');
        $this->assertSame($this->bruno, (int) $this->eventos('reclassificacao_categoria_registrada')->sole()->usuario_id);
        $this->assertSame($antes['reclassificacoes_categoria'] + 1, $this->retrato()['reclassificacoes_categoria'], 'uma operação só (INV-010)');
    }

    public function test_sem_o_dia_vale_hoje(): void
    {
        $a = $this->garrote()->id;

        $this->mudarCategoria([$a], 'adulto');

        $this->assertSame($this->hoje(), $this->diaDe(DB::table('reclassificacoes_categoria')->sole()->data));
    }

    /** LC2.19 (desenho 6): o futuro touro vai para `reprodutor` e perde a marca; o futuro rufião segue marcado. */
    public function test_a_marca_de_futuro_touro_vai_junto_e_o_garrote_vira_touro(): void
    {
        $comum = $this->garrote(['custo_aquisicao' => 1850])->id;
        $futuroTouro = $this->garrote(['custo_aquisicao' => 2100, 'funcao_reprodutiva' => 'touro'])->id;
        $futuroRufiao = $this->garrote(['custo_aquisicao' => 1990, 'funcao_reprodutiva' => 'rufiao'])->id;

        $this->mudarCategoria([$comum, $futuroTouro, $futuroRufiao], 'adulto', $this->dia(-1));

        $this->assertSame('adulto', $this->animalDb($comum)->categoria);
        $touro = $this->animalDb($futuroTouro);
        $this->assertSame('reprodutor', $touro->categoria, 'o futuro touro passa a touro');
        $this->assertNull($touro->funcao_reprodutiva, 'a marca vira a categoria');
        $rufiao = $this->animalDb($futuroRufiao);
        $this->assertSame('adulto', $rufiao->categoria);
        $this->assertSame('rufiao', $rufiao->funcao_reprodutiva, 'o rufião segue marcado');
    }

    public function test_o_dia_antes_da_chegada_o_de_amanha_e_o_animal_fora_do_rebanho_recusam(): void
    {
        $nova = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'data_entrada' => $this->dia(-5)]);
        $vendido = $this->garrote(['status' => 'vendido', 'data_saida' => $this->dia(-6)]);
        $sumido = $this->garrote(['status' => 'sumido', 'data_saida' => $this->dia(-6)]);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->mudarCategoria([$nova->id], 'adulto', $this->dia(-8), 'r-1'), "A novilha nº {$nova->id} chegou à fazenda em {$this->br($this->dia(-5))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $this->mudarCategoria([$nova->id], 'adulto', $this->dia(1), 'r-2'), 'A data não pode ser depois de hoje.');
        $this->recusado(fn () => $this->mudarCategoria([$vendido->id], 'adulto', null, 'r-3'));
        $this->recusado(fn () => $this->mudarCategoria([$sumido->id], 'adulto', null, 'r-4'));

        $this->assertSame($antes, $this->retrato());
        $this->mudarCategoria([$nova->id], 'adulto', $this->dia(-5), 'r-ok'); // controle: o dia da chegada passa
        $this->assertSame('adulto', $this->animalDb($nova->id)->categoria);
    }

    public function test_o_reenvio_com_a_mesma_chave_nao_muda_de_novo(): void
    {
        $a = $this->garrote()->id;
        $primeiro = $this->mudarCategoria([$a], 'adulto', $this->dia(-2), 'mesma');
        $antes = $this->retrato();

        $segundo = $this->mudarCategoria([$a], 'adulto', $this->dia(-2), 'mesma');

        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['reclassificacao']->id, $segundo['reclassificacao']->id);
        $this->assertSame($antes, $this->retrato());
    }

    // ---- a finalidade, com o dia -----------------------------------------------------------

    public function test_a_finalidade_muda_com_o_dia_e_guarda_o_de_antes(): void
    {
        $a = $this->garrote(['finalidade' => 'engorda'])->id;
        $b = $this->garrote(['finalidade' => 'recria'])->id;
        $c = $this->garrote(['finalidade' => null])->id;
        $dia = $this->dia(-4);

        $this->mudarFinalidade([$a, $b, $c], 'cria', $dia);

        foreach ([$a, $b, $c] as $id) {
            $this->assertSame('cria', $this->animalDb($id)->finalidade);
        }
        $linha = DB::table('reclassificacoes_finalidade')->sole();
        $this->assertSame($dia, $this->diaDe($linha->data));
        $guardado = json_encode(json_decode($linha->antes, true), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('engorda', $guardado);
        $this->assertStringContainsString('recria', $guardado);
    }

    public function test_a_finalidade_recusa_o_dia_antes_da_chegada_e_o_de_amanha(): void
    {
        $nova = $this->garrote(['data_entrada' => $this->dia(-5)]);

        $this->recusado(fn () => $this->mudarFinalidade([$nova->id], 'cria', $this->dia(-9)), "O garrote nº {$nova->id} chegou à fazenda em {$this->br($this->dia(-5))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $this->mudarFinalidade([$nova->id], 'cria', $this->dia(2), 'fin-2'), 'A data não pode ser depois de hoje.');
    }

    // ---- o bezerro só sai de bezerro pela desmama (LC2.21, QR1 com A) -----------------------

    public function test_o_bezerro_nao_muda_de_categoria_sem_a_desmama_e_ninguem_vira_bezerro_a_mao(): void
    {
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-60)]);
        $garrote = $this->garrote(['custo_aquisicao' => 1780]);
        $bezerra = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'custo_aquisicao' => 0, 'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $this->dia(-50)]);
        $antes = $this->retrato();

        // as frases da FR1, cada uma com o gênero do animal
        $this->recusado(fn () => $this->mudarCategoria([$bezerro->id], 'jovem', $this->dia(-1), 'q1-sai'), "O bezerro nº {$bezerro->id} só deixa de ser bezerro pela desmama.");
        $this->recusado(fn () => $this->mudarCategoria([$bezerra->id], 'jovem', $this->dia(-1), 'q1-sai-f'), "A bezerra nº {$bezerra->id} só deixa de ser bezerra pela desmama.");
        $this->recusado(fn () => $this->mudarCategoria([$bezerro->id], 'adulto', $this->dia(-1), 'q1-sai-2'));
        $this->recusado(fn () => $this->mudarCategoria([$garrote->id], 'bezerro', $this->dia(-1), 'q1-volta'), 'Nenhum animal volta a ser bezerro por aqui: desfaça a desmama dele.');
        // o pedido misto também cai inteiro: o garrote não muda sozinho
        $this->recusado(fn () => $this->mudarCategoria([$garrote->id, $bezerro->id], 'adulto', $this->dia(-1), 'q1-misto'));

        $this->assertSame($antes, $this->retrato());
        $this->assertSame('bezerro', $this->animalDb($bezerro->id)->categoria);
        $this->assertSame('jovem', $this->animalDb($garrote->id)->categoria);

        // controle: pela desmama o bezerro sai da categoria, e o garrote muda para adulto sem recusa
        app(DesmamaService::class)->registrar($this->bruno, $this->fazenda, [$bezerro->id], $this->dia(-1), 'q1-desmama', confirmaCedo: true);
        $this->assertSame('jovem', $this->animalDb($bezerro->id)->categoria);
        $this->mudarCategoria([$garrote->id], 'adulto', $this->dia(-1), 'q1-ok');
        $this->assertSame('adulto', $this->animalDb($garrote->id)->categoria);
    }

    // ---- a mudança fora de ordem (LC2.20) --------------------------------------------------

    public function test_a_mudanca_com_dia_antes_da_ultima_do_mesmo_tipo_no_mesmo_animal_e_recusada(): void
    {
        $a = $this->garrote(['finalidade' => 'engorda']);
        $outro = $this->garrote(['finalidade' => 'recria', 'custo_aquisicao' => 2330]);
        $cat = $this->mudarCategoria([$a->id], 'adulto', $this->dia(-3), 'ord-cat');
        $fin = $this->mudarFinalidade([$a->id], 'cria', $this->dia(-3), 'ord-fin');
        $antes = $this->retrato();

        // a frase completa está na FR1: o molde é "... mudou de categoria em dd/mm/aaaa. A data não pode ser antes disso."
        $m1 = $this->recusado(fn () => $this->mudarCategoria([$a->id], 'reprodutor', $this->dia(-5), 'ord-1'));
        $this->assertStringContainsString("mudou de categoria em {$this->br($this->dia(-3))}. A data não pode ser antes disso.", $m1);
        $m2 = $this->recusado(fn () => $this->mudarFinalidade([$a->id], 'recria', $this->dia(-4), 'ord-2'));
        $this->assertStringContainsString("mudou de finalidade em {$this->br($this->dia(-3))}. A data não pode ser antes disso.", $m2);
        $this->assertSame($antes, $this->retrato(), 'a recusa não grava nada');

        // controles: outro animal; o mesmo dia; a de outro tipo (a de finalidade não segura a de categoria); a desfeita não segura
        $this->mudarCategoria([$outro->id], 'adulto', $this->dia(-5), 'ord-outro');
        $this->mudarCategoria([$a->id], 'reprodutor', $this->dia(-3), 'ord-mesmo-dia');
        $this->assertSame('reprodutor', $this->animalDb($a->id)->categoria);
        $this->desfazer('reclassificacao_finalidade', $fin['reclassificacao']->id, 'ord-desfaz-fin');
        $this->mudarFinalidade([$a->id], 'recria', $this->dia(-6), 'ord-fin-livre');
        $this->assertSame('recria', $this->animalDb($a->id)->finalidade);
        $this->assertNotNull($cat);
    }

    // ---- desfazer --------------------------------------------------------------------------

    private function desfazer(string $tipo, int $id, string $chave = 'desfaz-1', ?string $motivo = null): array
    {
        return app(DesfazerReclassificacaoService::class)->desfazer($this->bruno, $this->fazenda, $tipo, $id, $chave, $motivo);
    }

    public function test_desfazer_a_categoria_devolve_a_de_cada_animal_e_a_marca(): void
    {
        $garrote = $this->garrote()->id;
        $futuroTouro = $this->garrote(['funcao_reprodutiva' => 'touro', 'custo_aquisicao' => 2100])->id;
        $novilha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 1450, 'finalidade' => 'cria'])->id;
        $r = $this->mudarCategoria([$garrote, $futuroTouro, $novilha], 'adulto', $this->dia(-3), 'cat-d');
        $linhaAntes = (array) DB::table('reclassificacoes_categoria')->sole();
        $antes = $this->retrato();

        $resposta = $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'desfaz-cat', 'errei a categoria');

        $this->assertFalse($resposta['reenvio_detectado']);
        $this->assertSame('jovem', $this->animalDb($garrote)->categoria);
        $this->assertSame('jovem', $this->animalDb($novilha)->categoria);
        $touro = $this->animalDb($futuroTouro);
        $this->assertSame('jovem', $touro->categoria);
        $this->assertSame('touro', $touro->funcao_reprodutiva, 'a marca volta');
        $linha = DB::table('desfazeres')->sole();
        $this->assertSame('reclassificacao_categoria', $linha->tipo);
        $this->assertSame($r['reclassificacao']->id, (int) $linha->registro_id);
        $this->assertSame('errei a categoria', $linha->motivo);
        $this->assertSame($this->bruno, (int) $this->eventos('reclassificacao_categoria_desfeita')->sole()->usuario_id);
        $this->assertSame($linhaAntes, (array) DB::table('reclassificacoes_categoria')->sole(), 'a mudança não muda (INV-026)');
        $this->assertSame($antes['desfazeres'] + 1, $this->retrato()['desfazeres']);
    }

    /** LC2.19: o desfazer só devolve a marca que a mudança tirou; a marca posta depois fica. */
    public function test_desfazer_a_categoria_deixa_a_marca_de_rufiao_posta_depois(): void
    {
        $garrote = $this->garrote(['custo_aquisicao' => 1777])->id;
        $futuroTouro = $this->garrote(['funcao_reprodutiva' => 'touro', 'custo_aquisicao' => 2345])->id;
        $r = $this->mudarCategoria([$garrote, $futuroTouro], 'adulto', $this->dia(-8), 'cat-m');
        Animal::where('id', $garrote)->update(['funcao_reprodutiva' => 'rufiao']);

        $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'desfaz-m');

        $a = $this->animalDb($garrote);
        $this->assertSame('jovem', $a->categoria);
        $this->assertSame('rufiao', $a->funcao_reprodutiva, 'a marca posta depois fica');
        $b = $this->animalDb($futuroTouro);
        $this->assertSame('jovem', $b->categoria);
        $this->assertSame('touro', $b->funcao_reprodutiva, 'a marca que a mudança tirou volta');
    }

    public function test_desfazer_a_categoria_recusa_quando_a_marca_de_agora_nao_vale_para_a_que_volta(): void
    {
        $id = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'custo_aquisicao' => 1611])->id;
        $r = $this->mudarCategoria([$id], 'jovem', $this->dia(-5), 'cat-j');
        Animal::where('id', $id)->update(['funcao_reprodutiva' => 'touro']);
        $antes = $this->retrato();

        $this->recusado(
            fn () => $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'desfaz-j'),
            "Não dá para desfazer: o garrote nº {$id} ganhou a marca de futuro touro depois desta mudança, e ela não vale para adulto. Tire a marca antes.",
        );

        $this->assertSame($antes, $this->retrato());
        $a = $this->animalDb($id);
        $this->assertSame('jovem', $a->categoria);
        $this->assertSame('touro', $a->funcao_reprodutiva);
    }

    public function test_desfazer_a_finalidade_devolve_a_de_cada_animal(): void
    {
        $a = $this->garrote(['finalidade' => 'engorda'])->id;
        $b = $this->garrote(['finalidade' => null])->id;
        $r = $this->mudarFinalidade([$a, $b], 'cria', $this->dia(-3), 'fin-d');

        $this->desfazer('reclassificacao_finalidade', $r['reclassificacao']->id, 'desfaz-fin');

        $this->assertSame('engorda', $this->animalDb($a)->finalidade);
        $this->assertNull($this->animalDb($b)->finalidade);
        $this->assertSame('reclassificacao_finalidade', DB::table('desfazeres')->sole()->tipo);
    }

    public function test_uma_mudanca_depois_e_uma_venda_depois_seguram_o_desfazer_e_o_fato_de_outro_animal_nao(): void
    {
        $a = $this->garrote()->id;
        $outro = $this->garrote(['custo_aquisicao' => 2230])->id;
        $primeira = $this->mudarCategoria([$a], 'adulto', $this->dia(-6), 'cat-a');
        $this->mudarCategoria([$outro], 'adulto', $this->dia(-2), 'cat-outro'); // outro animal: não segura
        $segunda = $this->mudarCategoria([$a], 'reprodutor', $this->dia(-3), 'cat-b');
        $antes = $this->retrato();

        try {
            $this->desfazer('reclassificacao_categoria', $primeira['reclassificacao']->id, 'tenta-1');
            $this->fail('a mudança seguinte devia segurar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: o touro nº {$a} mudou de categoria em {$this->br($this->dia(-3))}. Desfaça a mudança antes.", $e->getMessage());
            $this->assertSame(['tipo' => 'reclassificacao_categoria', 'id' => $segunda['reclassificacao']->id, 'animal_id' => $a, 'data' => $this->dia(-3)], $e->fato);
        }
        $this->assertSame($antes, $this->retrato());

        $this->desfazer('reclassificacao_categoria', $segunda['reclassificacao']->id, 'desfaz-b');
        app(VendaService::class)->registrar($this->bruno, $this->fazenda, [$a], 3050.0, $this->dia(-1), 'venda-a');
        try {
            $this->desfazer('reclassificacao_categoria', $primeira['reclassificacao']->id, 'tenta-2');
            $this->fail('a venda devia segurar');
        } catch (RecusaPorFato $e) {
            $this->assertSame("Não dá para desfazer: o boi nº {$a} foi vendido em {$this->br($this->dia(-1))}. Anule a venda antes.", $e->getMessage());
        }
    }

    public function test_desfazer_duas_vezes_e_recusado_e_o_reenvio_devolve_o_mesmo(): void
    {
        $a = $this->garrote()->id;
        $r = $this->mudarCategoria([$a], 'adulto', $this->dia(-2), 'cat-2x');
        $primeiro = $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'mesma');
        $antes = $this->retrato();

        $reenvio = $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'mesma');
        $mensagem = $this->recusado(fn () => $this->desfazer('reclassificacao_categoria', $r['reclassificacao']->id, 'outra'));

        $this->assertTrue($reenvio['reenvio_detectado']);
        $this->assertSame($primeiro['desfazer']->id, $reenvio['desfazer']->id);
        $this->assertStringContainsString('já foi desfeita', $mensagem);
        $this->assertSame($antes, $this->retrato());
    }

    // ---- a saída antes de uma mudança (E4-A1.10b) ------------------------------------------

    public function test_a_saida_com_dia_antes_de_uma_mudanca_nao_desfeita_e_recusada_e_o_mesmo_dia_passa(): void
    {
        $a = $this->garrote(['finalidade' => 'engorda']);
        $b = $this->garrote(['finalidade' => 'recria', 'custo_aquisicao' => 2050]);
        $cat = $this->mudarCategoria([$a->id], 'adulto', $this->dia(-3), 'cat-s');
        $fin = $this->mudarFinalidade([$b->id], 'cria', $this->dia(-3), 'fin-s');
        $mortes = app(MorteService::class);
        $antes = $this->retrato();

        // LC2.17/E4-A1.10b: a frase da saída segue o molde dos outros fatos ("... em dd/mm/aaaa. A data não pode ser antes disso.").
        $this->recusado(fn () => $mortes->registrar($this->bruno, $this->fazenda, [$a->id], 'raio', $this->dia(-5), 'm-1'), "O boi nº {$a->id} mudou de categoria em {$this->br($this->dia(-3))}. A data não pode ser antes disso.");
        $this->recusado(fn () => $mortes->registrar($this->bruno, $this->fazenda, [$b->id], 'raio', $this->dia(-5), 'm-2'), "O garrote nº {$b->id} mudou de finalidade em {$this->br($this->dia(-3))}. A data não pode ser antes disso.");
        $this->assertSame($antes, $this->retrato());

        // controles: o mesmo dia passa; a mudança desfeita não segura mais
        $mortes->registrar($this->bruno, $this->fazenda, [$a->id], 'raio', $this->dia(-3), 'm-3');
        $this->assertSame('morto', $this->animalDb($a->id)->status);
        $this->desfazer('reclassificacao_finalidade', $fin['reclassificacao']->id, 'desfaz-fin-s');
        $mortes->registrar($this->bruno, $this->fazenda, [$b->id], 'raio', $this->dia(-5), 'm-4');
        $this->assertSame('morto', $this->animalDb($b->id)->status);
        $this->assertSame($cat['reclassificacao']->id, DB::table('reclassificacoes_categoria')->sole()->id);
    }

    // ---- a sugestão da novilha que pariu ---------------------------------------------------

    /** LC2.15: "Agora não" é só do site; a API lista `{animal_id, frase}` até a mudança ou o desfazer do parto. */
    public function test_a_novilha_que_pariu_gera_a_sugestao_e_a_vaca_nao(): void
    {
        $novilha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 2100]);
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $dia = $this->dia(-2);
        $nasc = app(NascimentoService::class);
        $this->assertSame([], $this->sugestoes());

        $r = $nasc->registrar($this->bruno, $this->fazenda, [['mae_id' => $novilha->id, 'sexo' => 'macho']], $dia, 'nasc-n');
        $nasc->registrar($this->bruno, $this->fazenda, [['mae_id' => $vaca->id, 'sexo' => 'femea']], $dia, 'nasc-v');

        $this->assertSame(
            [['animal_id' => $novilha->id, 'frase' => "A novilha nº {$novilha->id} pariu em {$this->br($dia)}. Passar para vaca?"]],
            $this->sugestoes()
        );

        // "Passar": a mudança de categoria resolve; o sistema não muda nada sozinho
        $this->assertSame('jovem', $this->animalDb($novilha->id)->categoria);
        $this->mudarCategoria([$novilha->id], 'adulto', $this->hoje(), 'passar');
        $this->assertSame([], $this->sugestoes());

        // controle: sem o parto (nascimento desfeito) não há sugestão
        $outra = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 2250]);
        $r2 = $nasc->registrar($this->bruno, $this->fazenda, [['mae_id' => $outra->id, 'sexo' => 'femea']], $dia, 'nasc-o');
        $this->assertCount(1, $this->sugestoes());
        app(DesfazerNascimentoService::class)->desfazer($this->bruno, $this->fazenda, $r2['nascimento']->id, 'desfaz-nasc-o');
        $this->assertSame([], $this->sugestoes());
        $this->assertNotNull($r);
    }

    /** LC2.9: o parto do nascido morto é parto e também gera a sugestão; a vaca e o parto desfeito não. */
    public function test_a_novilha_com_nascido_morto_ganha_a_sugestao(): void
    {
        $novilha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'custo_aquisicao' => 2180]);
        $vaca = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        $dia = $this->dia(-3);
        $nasc = app(NascimentoService::class);
        $this->assertSame([], $this->sugestoes());

        $r = $nasc->registrar($this->bruno, $this->fazenda, [['mae_id' => $novilha->id, 'nasceu_morto' => true]], $dia, 'morto-n');
        $nasc->registrar($this->bruno, $this->fazenda, [['mae_id' => $vaca->id, 'nasceu_morto' => true]], $dia, 'morto-v');

        $this->assertSame(
            [['animal_id' => $novilha->id, 'frase' => "A novilha nº {$novilha->id} pariu em {$this->br($dia)}. Passar para vaca?"]],
            $this->sugestoes()
        );

        // controle: o parto desfeito tira a sugestão
        app(DesfazerNascimentoService::class)->desfazer($this->bruno, $this->fazenda, $r['nascimento']->id, 'desfaz-morto-n');
        $this->assertSame([], $this->sugestoes());
    }

    /** @return list<array{animal_id: int, frase: string}> */
    private function sugestoes(): array
    {
        return collect(app(PendenciasDoRebanho::class)->de($this->bruno, $this->fazenda)['sugestoes'])
            ->map(fn ($s) => ['animal_id' => $s['animal_id'], 'frase' => $s['frase']])->values()->all();
    }
}
