<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Nascimento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalAnimal\Concerns\PreparaCorrecaoETroca;
use Tests\TestCase;

/**
 * Item do parto (IPA-A11, P3 = A): o parto acompanha o bezerro no histórico das duas mães.
 *  - a mãe de antes mantém a linha do parto e ganha `filhotes_que_sairam` ({id, sexo, categoria, para_mae_id, para_mae_sexo, para_mae_categoria});
 *  - a mãe nova ganha um item `parto` no dia da raiz, sem `nascimento_id`, `pela_correcao: true`, sem desfazer;
 *  - gêmeos do mesmo dia que vieram para a mesma mãe fazem um item só; a mãe de antes que perde só um dos gêmeos lista só esse;
 *  - a volta à mãe de antes tira tudo.
 * Dias e valores diferentes entre si (R3); `dia(n)` é n dias antes de hoje.
 */
class HistoricoDoPartoCorrigidoTest extends TestCase
{
    use PreparaCorrecaoETroca;
    use RefreshDatabase;

    private int $chave = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function vaca(string $categoria = 'adulto'): Animal
    {
        return $this->animal(['sexo' => 'femea', 'categoria' => $categoria, 'data_entrada' => $this->dia(900)]);
    }

    /** @param  list<string>  $sexos */
    private function parto(Animal $mae, int $diasAtras, array $sexos = ['macho'], bool $prematuro = false): array
    {
        $dia = $this->dia($diasAtras);
        $crias = array_map(fn (string $sexo) => $this->animal([
            'sexo' => $sexo, 'categoria' => 'bezerro', 'mae_id' => $mae->id, 'tipo_origem' => 'nascido_na_fazenda',
            'data_entrada' => $dia, 'custo_aquisicao' => 0,
        ]), $sexos);
        Nascimento::create([
            'fazenda_id' => $this->fazenda, 'mae_id' => $mae->id, 'animal_ids' => array_map(fn ($c) => $c->id, $crias), 'mortos' => 0,
            'modo' => 'um_a_um', 'data_nascimento' => $dia.' 08:00:00', 'prematuro' => $prematuro,
            'chave_idempotencia' => 'parto-hist-'.++$this->chave,
        ]);

        return $crias;
    }

    private function partosDe(Animal $mae): array
    {
        return array_values(array_filter($this->historicoDe($mae->id), fn ($i) => $i['tipo'] === 'parto'));
    }

    private function passarPara(Animal $cria, ?Animal $mae): void
    {
        DB::table('animais')->where('id', $cria->id)->update(['mae_id' => $mae?->id]);
    }

    public function test_a_mae_de_antes_mantem_o_parto_e_lista_o_bezerro_que_saiu(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$bezerro] = $this->parto($antes, 400, ['femea']);
        $this->passarPara($bezerro, $nova);

        $partos = $this->partosDe($antes);

        $this->assertCount(1, $partos);
        $this->assertNotNull($partos[0]['nascimento_id']);
        $this->assertFalse($partos[0]['pela_correcao']);
        $this->assertSame([[
            'id' => $bezerro->id, 'sexo' => 'femea', 'categoria' => 'bezerro',
            'para_mae_id' => $nova->id, 'para_mae_sexo' => 'femea', 'para_mae_categoria' => 'adulto',
        ]], $partos[0]['filhotes_que_sairam']);
    }

    public function test_a_mae_nova_ganha_o_parto_no_dia_do_nascimento_sem_desfazer(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$bezerro] = $this->parto($antes, 365, ['macho'], true);
        $this->passarPara($bezerro, $nova);

        $partos = $this->partosDe($nova);

        $this->assertCount(1, $partos);
        $this->assertSame($this->dia(365), $partos[0]['data']);
        $this->assertNull($partos[0]['nascimento_id']);
        $this->assertTrue($partos[0]['pela_correcao']);
        $this->assertSame([$bezerro->id], $partos[0]['filhotes']);
        $this->assertNull($partos[0]['desfeita']);
        $this->assertSame([], $partos[0]['filhotes_que_sairam']);
        $this->assertSame([['id' => $bezerro->id, 'sexo' => 'macho', 'categoria' => 'bezerro']], $partos[0]['filhotes_que_entraram']);
        $this->assertTrue($partos[0]['prematuro']);
        $this->assertFalse($partos[0]['nasceu_morto']);
    }

    public function test_gemeos_para_a_mesma_mae_fazem_um_item_so_e_a_de_antes_lista_os_dois(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca('jovem');
        [$a, $b] = $this->parto($antes, 280, ['macho', 'femea']);
        $this->passarPara($a, $nova);
        $this->passarPara($b, $nova);

        $daNova = $this->partosDe($nova);
        $deAntes = $this->partosDe($antes);

        $this->assertCount(1, $daNova);
        $this->assertSame([$a->id, $b->id], $daNova[0]['filhotes']);
        $this->assertCount(1, $deAntes);
        $this->assertSame([$a->id, $b->id], array_column($deAntes[0]['filhotes_que_sairam'], 'id'));
        $this->assertSame('jovem', $deAntes[0]['filhotes_que_sairam'][0]['para_mae_categoria']);
    }

    public function test_a_mae_de_antes_que_perde_so_um_dos_gemeos_lista_so_esse(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$fica, $sai] = $this->parto($antes, 310, ['macho', 'macho']);
        $this->passarPara($sai, $nova);

        $deAntes = $this->partosDe($antes);

        $this->assertCount(1, $deAntes);
        $this->assertSame([$fica->id, $sai->id], $deAntes[0]['filhotes']);
        $this->assertSame([$sai->id], array_column($deAntes[0]['filhotes_que_sairam'], 'id'));
        $this->assertSame([$sai->id], $this->partosDe($nova)[0]['filhotes']);
    }

    public function test_bezerros_de_dias_diferentes_dao_um_item_por_dia_na_mae_nova(): void
    {
        $a1 = $this->vaca();
        $a2 = $this->vaca();
        $nova = $this->vaca();
        [$b1] = $this->parto($a1, 700);
        [$b2] = $this->parto($a2, 330);
        $this->passarPara($b1, $nova);
        $this->passarPara($b2, $nova);

        $partos = $this->partosDe($nova);

        $this->assertSame([$this->dia(330), $this->dia(700)], array_column($partos, 'data'));
    }

    public function test_o_parto_proprio_da_mae_nao_vira_pela_correcao(): void
    {
        $mae = $this->vaca();
        $this->parto($mae, 500, ['femea']);

        $partos = $this->partosDe($mae);

        $this->assertCount(1, $partos);
        $this->assertFalse($partos[0]['pela_correcao']);
        $this->assertSame([], $partos[0]['filhotes_que_sairam']);
    }

    public function test_a_volta_para_a_mae_de_antes_pela_correcao_tira_as_duas_marcas(): void
    {
        $antes = $this->vaca();
        $nova = $this->vaca();
        [$bezerro] = $this->parto($antes, 600);

        $this->corrigir($bezerro->id, ['mae_id' => $nova->id], 'volta-ida')->assertSuccessful();
        $this->assertCount(1, $this->partosDe($nova));
        $this->assertCount(1, $this->partosDe($antes)[0]['filhotes_que_sairam']);

        $this->corrigir($bezerro->id, ['mae_id' => $antes->id], 'volta-vinda')->assertSuccessful();

        $this->assertSame([], $this->partosDe($nova));
        $this->assertSame([], $this->partosDe($antes)[0]['filhotes_que_sairam']);
    }

    public function test_tirar_a_mae_deixa_a_de_antes_com_o_bezerro_sem_mae_nova(): void
    {
        $antes = $this->vaca();
        [$bezerro] = $this->parto($antes, 450);
        $this->passarPara($bezerro, null);

        $sairam = $this->partosDe($antes)[0]['filhotes_que_sairam'];

        $this->assertSame($bezerro->id, $sairam[0]['id']);
        $this->assertNull($sairam[0]['para_mae_id']);
    }

    /** R4 do PR #131 (defesa extra): um `mae_id` que apontasse para outra fazenda não mostra o sexo nem a categoria do animal de lá. */
    public function test_a_mae_nova_de_outra_fazenda_nao_aparece_na_ficha(): void
    {
        $antes = $this->vaca();
        [$bezerro] = $this->parto($antes, 520, ['femea']);
        $vizinha = $this->animal(['sexo' => 'femea', 'categoria' => 'jovem', 'data_entrada' => $this->dia(700)], $this->outraFazenda());
        $this->passarPara($bezerro, $vizinha);

        $sairam = $this->partosDe($antes)[0]['filhotes_que_sairam'];

        $this->assertSame($bezerro->id, $sairam[0]['id']);
        $this->assertNull($sairam[0]['para_mae_id']);
        $this->assertNull($sairam[0]['para_mae_sexo']);
        $this->assertNull($sairam[0]['para_mae_categoria']);
    }
}
