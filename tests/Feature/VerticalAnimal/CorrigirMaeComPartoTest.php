<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Nascimento;
use App\Services\Desfazer\DesfazerNascimentoService;
use App\Support\Rebanho\PartosDoRebanho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Item do parto (IPA-A2, DPA6, P1 = A): "Corrigir o cadastro" ao trocar a mãe confere SÓ AS RECUSAS das regras do parto:
 *  - a mãe nova que hoje é bezerra: "A bezerra nº N não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes." (F5);
 *  - outro parto da mãe nova a 1 a 239 dias do dia do bezerro: F1 sem o fim da F2 (a correção não manda desfazer nada);
 *  - o mesmo dia passa (o bezerro entra naquele parto, como gêmeo); de 240 a 329 dias passa, SEM pergunta;
 *  - o animal que não nasceu na fazenda (comprado) não tem parto aqui: não confere o intervalo, só a bezerra;
 *  - tirar a mãe não confere nada; corrigir outro campo não confere a mãe de antes.
 * O dia do bezerro é o do nascimento na raiz da cadeia de transferências (o caso transferido mora em `VerticalNascimento/PartosPeloBezerroTest`).
 * Escritos antes do código (IPA-A5/A7): as recusas novas falham hoje porque a correção só confere sexo, fazenda e descendência.
 * Dias e valores diferentes em tudo (R3); `dia(n)` é n dias antes de hoje.
 */
class CorrigirMaeComPartoTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    private int $chave = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function chave(): string
    {
        return 'corrige-mae-'.++$this->chave;
    }

    private function vaca(array $extra = []): Animal
    {
        return $this->animal($extra + ['sexo' => 'femea', 'categoria' => 'adulto', 'data_entrada' => $this->dia(900)]);
    }

    /**
     * Um parto da mãe, `$diasAtras` dias antes de hoje: a linha de `nascimentos` e o bezerro vivo (ou só o nascido morto).
     *
     * @return Animal o bezerro (o último, se forem vários)
     */
    private function parto(Animal $mae, int $diasAtras, int $vivos = 1, int $mortos = 0): ?Animal
    {
        $dia = $this->dia($diasAtras);
        $crias = [];
        for ($i = 0; $i < $vivos; $i++) {
            $crias[] = $this->animal([
                'sexo' => $i % 2 === 0 ? 'macho' : 'femea', 'categoria' => 'bezerro', 'mae_id' => $mae->id,
                'tipo_origem' => 'nascido_na_fazenda', 'data_entrada' => $dia, 'custo_aquisicao' => 0,
            ]);
        }
        Nascimento::create([
            'fazenda_id' => $this->fazenda, 'mae_id' => $mae->id, 'animal_ids' => array_map(fn ($c) => $c->id, $crias), 'mortos' => $mortos,
            'modo' => 'um_a_um', 'data_nascimento' => $dia.' 08:00:00', 'chave_idempotencia' => 'parto-'.$mae->id.'-'.$diasAtras.'-'.count($crias),
        ]);

        return $crias === [] ? null : end($crias);
    }

    private function f1(Animal $mae, int $diasAtrasDoVizinho): string
    {
        $rotulo = $mae->categoria === 'jovem' ? 'A novilha' : 'A vaca';

        return "{$rotulo} nº {$mae->id} pariu em {$this->br($this->dia($diasAtrasDoVizinho))}. Entre dois partos da mesma vaca, passam pelo menos 8 meses.";
    }

    private function maeDe(Animal $animal): ?int
    {
        $mae = DB::table('animais')->where('id', $animal->id)->value('mae_id');

        return $mae === null ? null : (int) $mae;
    }

    // ---- a bezerra não é mãe (F5) -----------------------------------------------------------

    public function test_a_mae_nova_bezerra_e_recusada_com_a_frase_e_nada_muda(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 300);
        $bezerra = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $foto = $this->fotografia();

        $resposta = $this->corrigir($cria->id, ['mae_id' => $bezerra->id], $this->chave());

        $resposta->assertStatus(422);
        $this->assertSame("A bezerra nº {$bezerra->id} não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes.", $resposta->json('mensagem'));
        $this->assertSame($foto, $this->fotografia());
        $this->assertSame($velha->id, $this->maeDe($cria));

        // O controle: a mesma fêmea, depois de desmamada (novilha), passa.
        DB::table('animais')->where('id', $bezerra->id)->update(['categoria' => 'jovem']);
        $this->corrigir($cria->id, ['mae_id' => $bezerra->id], $this->chave())->assertSuccessful();
        $this->assertSame($bezerra->id, $this->maeDe($cria));
    }

    public function test_a_regra_da_bezerra_vale_tambem_para_o_animal_comprado(): void
    {
        $comprado = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'tipo_origem' => 'comprado', 'data_entrada' => $this->dia(40)]);
        $bezerra = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $foto = $this->fotografia();

        $resposta = $this->corrigir($comprado->id, ['mae_id' => $bezerra->id], $this->chave());

        $resposta->assertStatus(422);
        $this->assertSame("A bezerra nº {$bezerra->id} não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes.", $resposta->json('mensagem'));
        $this->assertSame($foto, $this->fotografia());
    }

    public function test_a_bezerra_vem_antes_do_intervalo_e_depois_da_fazenda_e_do_macho(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 400);
        $bezerraComParto = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $this->parto($bezerraComParto, 360);   // 40 dias do bezerro: o intervalo recusaria, mas a bezerra vem primeiro
        $bezerroMacho = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $deOutra = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)], $this->outraFazenda());

        $this->corrigir($cria->id, ['mae_id' => $bezerraComParto->id], $this->chave())->assertStatus(422)
            ->assertJsonPath('mensagem', "A bezerra nº {$bezerraComParto->id} não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes.");
        $this->corrigir($cria->id, ['mae_id' => $bezerroMacho->id], $this->chave())->assertStatus(422)
            ->assertJsonPath('mensagem', "O bezerro nº {$bezerroMacho->id} não pode ser a mãe: é macho.");
        $this->corrigir($cria->id, ['mae_id' => $deOutra->id], $this->chave())->assertStatus(422)
            ->assertJsonPath('mensagem', 'A mãe escolhida não pertence a esta fazenda.');
        $this->assertSame($velha->id, $this->maeDe($cria));
    }

    // ---- o intervalo: só as recusas, sem a F2 e sem a pergunta -------------------------------

    public function test_outro_parto_da_mae_nova_de_1_a_239_dias_e_recusado_com_a_f1_sem_o_fim_da_f2(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 500);
        $foto = $this->fotografia();

        // Cada distância com uma mãe nova só dela, antes e depois do dia do bezerro (o vizinho citado é o do outro parto).
        foreach ([[1, 'antes'], [2, 'depois'], [3, 'antes'], [100, 'depois'], [239, 'antes'], [239, 'depois']] as [$distancia, $lado]) {
            $nova = $this->vaca();
            $diaDoVizinho = $lado === 'antes' ? 500 + $distancia : 500 - $distancia;
            $this->parto($nova, $diaDoVizinho);
            $foto = $this->fotografia();

            $resposta = $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave());

            $resposta->assertStatus(422);
            $this->assertSame($this->f1($nova, $diaDoVizinho), $resposta->json('mensagem'), "{$distancia} dias {$lado}");
            $this->assertStringNotContainsString('desfaça', $resposta->json('mensagem'), 'a correção não manda desfazer o nascimento (sem a F2)');
            $this->assertNull($resposta->json('pergunta'), 'a correção nunca pergunta');
            $this->assertSame($foto, $this->fotografia());
            $this->assertSame($velha->id, $this->maeDe($cria));
        }
    }

    public function test_a_f1_da_correcao_cita_o_parto_mais_perto_e_a_novilha_so_muda_o_comeco(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 600);
        $novilha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'data_entrada' => $this->dia(900)]);
        $this->parto($novilha, 790);   // 190 dias antes
        $this->parto($novilha, 545);   // 55 dias depois: o mais perto

        $resposta = $this->corrigir($cria->id, ['mae_id' => $novilha->id], $this->chave());

        $resposta->assertStatus(422);
        $this->assertSame($this->f1($novilha, 545), $resposta->json('mensagem'));
        $this->assertStringStartsWith("A novilha nº {$novilha->id} pariu em ", $resposta->json('mensagem'));
    }

    public function test_o_mesmo_dia_passa_e_o_bezerro_entra_naquele_parto_como_gemeo(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 350);
        $nova = $this->vaca();
        $this->parto($nova, 350);
        $eventos = $this->eventos();

        $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave())->assertSuccessful();

        $this->assertSame($nova->id, $this->maeDe($cria));
        $this->assertGreaterThan($eventos, $this->eventos(), 'a correção vira evento');
        $this->assertSame([$this->dia(350)], PartosDoRebanho::dias($this->fazenda, [$nova->id])[$nova->id], 'um parto só: o dia do bezerro é o do parto dela');
    }

    public function test_de_240_a_329_dias_passa_sem_pergunta(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 700);

        foreach ([240, 284, 309, 329] as $distancia) {
            $nova = $this->vaca();
            $this->parto($nova, 700 + $distancia);

            $resposta = $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave());

            $resposta->assertSuccessful();
            $this->assertNull($resposta->json('codigo'), "{$distancia} dias: sem pergunta");
            $this->assertNull($resposta->json('pergunta'));
            $this->assertSame($nova->id, $this->maeDe($cria), "{$distancia} dias");
        }
    }

    public function test_330_dias_ou_mais_passa(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 800);
        $nova = $this->vaca();
        $this->parto($nova, 800 + 330);
        $this->parto($nova, 800 - 331);   // do outro lado: 331 dias depois

        $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave())->assertSuccessful();
        $this->assertSame($nova->id, $this->maeDe($cria));
    }

    public function test_o_parto_desfeito_da_mae_nova_nao_conta(): void
    {
        $velha = $this->vaca();
        $cria = $this->parto($velha, 450);
        $nova = $this->vaca();
        $this->parto($nova, 480);
        $nascimento = Nascimento::where('mae_id', $nova->id)->firstOrFail();
        $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave())->assertStatus(422);   // a 30 dias: o controle

        app(DesfazerNascimentoService::class)->desfazer($this->usuarioId, $this->fazenda, $nascimento->id, 'desfaz-parto-da-nova');

        $this->corrigir($cria->id, ['mae_id' => $nova->id], $this->chave())->assertSuccessful();
    }

    // ---- o que não confere o intervalo ---------------------------------------------------------

    public function test_o_animal_comprado_ganha_uma_mae_que_pariu_ha_10_dias_e_passa(): void
    {
        $nova = $this->vaca();
        $this->parto($nova, 10);
        $comprado = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro', 'tipo_origem' => 'comprado', 'data_entrada' => $this->dia(12)]);

        $this->corrigir($comprado->id, ['mae_id' => $nova->id], $this->chave())->assertSuccessful();

        $this->assertSame($nova->id, $this->maeDe($comprado));
    }

    public function test_o_animal_do_patrimonio_inicial_tambem_nao_confere_o_intervalo(): void
    {
        $nova = $this->vaca();
        $this->parto($nova, 25);
        $inicial = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'tipo_origem' => 'patrimonio_inicial', 'data_entrada' => $this->dia(30)]);

        $this->corrigir($inicial->id, ['mae_id' => $nova->id], $this->chave())->assertSuccessful();

        $this->assertSame($nova->id, $this->maeDe($inicial));
    }

    public function test_tirar_a_mae_passa_mesmo_quando_a_de_antes_e_uma_bezerra_antiga(): void
    {
        $bezerraAntiga = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $cria = $this->parto($bezerraAntiga, 300);   // dado de antes da regra: a mãe é bezerra

        $this->corrigir($cria->id, ['mae_id' => null], $this->chave())->assertSuccessful();

        $this->assertNull($this->maeDe($cria));
    }

    public function test_corrigir_a_raca_nao_confere_a_mae_de_antes(): void
    {
        $bezerraAntiga = $this->animal(['sexo' => 'femea', 'categoria' => 'bezerro', 'data_entrada' => $this->dia(900)]);
        $cria = $this->parto($bezerraAntiga, 300);

        $this->corrigir($cria->id, ['raca' => 'Girolando'], $this->chave())->assertSuccessful();

        $this->assertSame('Girolando', DB::table('animais')->where('id', $cria->id)->value('raca'));
        $this->assertSame($bezerraAntiga->id, $this->maeDe($cria));
    }
}
