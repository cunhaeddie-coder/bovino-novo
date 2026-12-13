<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Etapa 4, pacote 2 (RB6, desenho 9, DE14): a identificação do animal (brinco, tatuagem ou chip), um campo de texto
 * opcional que não se repete entre os animais ativos da fazenda. Aparece junto do número ("Novilha nº 38 · brinco
 * 2041"), entra na busca da lista e nas telas de escolher animais, e o animal que saiu do rebanho libera a dela
 * (o `UNIQUE(fazenda_id, identificacao_ativa)` da coluna gerada). A frase da recusa sai do UNIQUE, nunca um erro 500.
 * Escritos antes do código (E4-A2.04): hoje falham porque falta a coluna, a rota e a frase.
 * Valores diferentes em tudo (R3).
 *
 * LACUNA (todo o arquivo): o parâmetro `busca` da lista (hoje não há busca) e a chave `identificacao` na ficha e na
 * lista são a leitura mais provável; o desenho só mostra o resultado na tela.
 */
class IdentificacaoTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    // ---- mostrada e buscável -----------------------------------------------------------------------

    public function test_da_a_identificacao_e_ela_aparece_na_ficha_na_lista_e_na_busca(): void
    {
        $novilha = $this->animal(['raca' => 'Girolando']);
        $outra = $this->animal(['identificacao' => '3077']);
        $semBrinco = $this->animal();

        $this->corrigir($novilha->id, ['identificacao' => '2041'], 'brinco-1')->assertSuccessful();

        $this->assertSame('2041', DB::table('animais')->where('id', $novilha->id)->value('identificacao'));
        $this->auth()->getJson("/api/animais/{$novilha->id}?fazenda_id={$this->fazenda}")->assertOk()->assertJsonPath('animal.identificacao', '2041');
        $lista = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();
        $porId = collect($lista->json('animais'))->keyBy('id');
        $this->assertSame('2041', $porId[$novilha->id]['identificacao']);
        $this->assertSame('3077', $porId[$outra->id]['identificacao']);
        $this->assertNull($porId[$semBrinco->id]['identificacao'], 'o animal sem brinco não tem identificação');

        $busca = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2041")->assertOk();
        $this->assertSame([$novilha->id], collect($busca->json('animais'))->pluck('id')->all(), 'a busca acha pelo brinco');
        $nada = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=9999")->assertOk();
        $this->assertSame([], $nada->json('animais'), 'o controle: brinco que ninguém tem não acha ninguém');
    }

    public function test_a_identificacao_entra_no_historico_com_o_valor_de_antes(): void
    {
        $animal = $this->animal();

        $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-a')->assertSuccessful();
        $this->corrigir($animal->id, ['identificacao' => '2041-B'], 'brinco-b')->assertSuccessful();

        $itens = array_values(array_filter($this->historicoDe($animal->id), fn ($i) => $i['tipo'] === 'cadastro'));
        $this->assertSame([['identificacao' => '2041'], ['identificacao' => null]], array_column($itens, 'antes'));
        $this->assertSame([['identificacao' => '2041-B'], ['identificacao' => '2041']], array_column($itens, 'depois'));
        $this->assertSame('Bruno Costa', $itens[0]['por']);
    }

    public function test_tirar_a_identificacao_libera_o_numero_para_outro_animal(): void
    {
        $primeiro = $this->animal(['identificacao' => '2041']);
        $segundo = $this->animal();

        $this->corrigir($primeiro->id, ['identificacao' => null], 'brinco-tira')->assertSuccessful();
        $this->corrigir($segundo->id, ['identificacao' => '2041'], 'brinco-reusa')->assertSuccessful();

        $this->assertNull(DB::table('animais')->where('id', $primeiro->id)->value('identificacao'));
        $this->assertSame('2041', DB::table('animais')->where('id', $segundo->id)->value('identificacao'));
        $this->assertSame('2041', $this->correcoesDe($primeiro->id)['antes']['identificacao']);
    }

    // ---- não se repete entre os ativos (a frase do desenho 9) ----------------------------------------

    public function test_a_identificacao_repetida_entre_os_ativos_e_recusada_com_a_frase_do_desenho_9(): void
    {
        $dona = $this->animal(['identificacao' => '2041']);
        $outra = $this->animal();
        $foto = $this->fotografia();

        $resposta = $this->corrigir($outra->id, ['identificacao' => '2041'], 'brinco-repetido');

        $resposta->assertStatus(422); // a recusa de regra, nunca um 500 do UNIQUE
        $resposta->assertJsonPath('mensagem', "O brinco 2041 já é da novilha nº {$dona->id}.");
        $this->assertSame($foto, $this->fotografia(), 'a recusa não grava nada');
        $this->corrigir($outra->id, ['identificacao' => '2042'], 'brinco-novo')->assertSuccessful(); // o controle: outro número passa
    }

    public function test_a_mesma_identificacao_vale_em_outra_fazenda(): void
    {
        $vizinha = $this->outraFazenda();
        $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal();

        $this->corrigir($nossa->id, ['identificacao' => '2041'], 'brinco-igual-na-vizinha')->assertSuccessful();

        $this->assertSame(2, DB::table('animais')->where('identificacao', '2041')->count());
    }

    public function test_o_animal_que_saiu_do_rebanho_libera_a_identificacao_dele(): void
    {
        foreach (['vendido', 'morto', 'desfeito', 'transferido'] as $i => $status) {
            $saiu = $this->animal(['identificacao' => "B-{$status}"]);
            DB::table('animais')->where('id', $saiu->id)->update(['status' => $status, 'data_saida' => $this->dia(3)]);
            $novo = $this->animal();

            $this->corrigir($novo->id, ['identificacao' => "B-{$status}"], "brinco-do-{$status}")->assertSuccessful();

            $this->assertSame("B-{$status}", DB::table('animais')->where('id', $novo->id)->value('identificacao'), "o brinco do animal {$status} fica livre");
            $this->assertSame("B-{$status}", DB::table('animais')->where('id', $saiu->id)->value('identificacao'), 'o animal que saiu guarda o dele, para o histórico');
        }
    }

    public function test_o_unique_gerado_recusa_o_segundo_ativo_e_aceita_o_controle(): void
    {
        $this->animal(['identificacao' => '2041']);
        $this->animal(['identificacao' => '2041'], $this->outraFazenda()); // outra fazenda: passa
        $saido = $this->animal(['identificacao' => '2041', 'status' => 'vendido', 'data_saida' => $this->dia(2)]); // quem saiu: passa
        $this->assertNotNull($saido->id);

        try {
            $this->animal(['identificacao' => '2041']);
            $this->fail('o segundo ativo com o mesmo brinco na mesma fazenda tem de ser recusado pelo banco');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode(), 'violação de unicidade, não coluna que falta');
        }
        $this->assertSame(1, DB::table('animais')->where('fazenda_id', $this->fazenda)->where('status', 'ativo')->where('identificacao', '2041')->count());
    }

    // ---- o reenvio e o acesso -------------------------------------------------------------------------

    public function test_o_reenvio_da_mesma_chave_nao_grava_duas_vezes_nem_recusa_como_repetido(): void
    {
        $animal = $this->animal();
        $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-reenvio')->assertSuccessful();
        $foto = $this->fotografia();

        $segunda = $this->corrigir($animal->id, ['identificacao' => '2041'], 'brinco-reenvio');

        $segunda->assertSuccessful();
        $segunda->assertJsonPath('reenvio_detectado', true);
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_a_identificacao_de_outra_fazenda_nao_aparece_na_lista_nem_na_busca(): void
    {
        $vizinha = $this->outraFazenda();
        $deles = $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal(['identificacao' => '2050']);
        $estranha = $this->umaSegundaPessoa('carla@fora.com', []);

        $busca = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2041")->assertOk();
        $this->assertSame([], $busca->json('animais'), 'o brinco da outra fazenda não aparece na nossa busca');
        $this->auth()->getJson("/api/animais?fazenda_id={$vizinha}")->assertStatus(422);
        $this->comoPessoa($estranha)->getJson("/api/animais?fazenda_id={$this->fazenda}&busca=2050")->assertStatus(422);
        $this->auth()->getJson("/api/animais/{$deles->id}?fazenda_id={$this->fazenda}")->assertStatus(422);
        $this->assertNotNull($nossa->id);
    }

    public function test_a_identificacao_da_outra_fazenda_nao_aparece_na_frase_da_recusa(): void
    {
        // a frase "O brinco X já é de…" só cita o animal da própria fazenda: o da vizinha nem conta como repetido
        $vizinha = $this->outraFazenda();
        $this->animal(['identificacao' => '2041'], $vizinha);
        $nossa = $this->animal();

        $this->corrigir($nossa->id, ['identificacao' => '2041'], 'brinco-vizinha')->assertSuccessful();

        $this->assertCount(2, Animal::where('identificacao', '2041')->get());
    }
}
