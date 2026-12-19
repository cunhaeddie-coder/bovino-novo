<?php

namespace Tests\Feature\VerticalNascimento;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Services\NascimentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PreparaRebanhoDoPacote2;
use Tests\TestCase;

/**
 * Item do parto (IPA-A1, DPA2, PA4; INV-073): quem pode ser a mãe de um Nascimento. Uma fêmea que hoje é bezerra não é mãe, e a
 * ordem das recusas é: a fazenda, a "a sexar", o macho, a bezerra, a data antes da chegada e o intervalo. Escrito antes do código.
 */
class MaeDoPartoTest extends TestCase
{
    use PreparaRebanhoDoPacote2;
    use RefreshDatabase;

    private int $chaves = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararFazenda();
    }

    private function parir(Animal $mae, ?string $dia = null): array
    {
        return app(NascimentoService::class)->registrar(
            $this->bruno, $this->fazenda, [['mae_id' => $mae->id, 'sexo' => 'macho', 'peso_nascimento' => 32.5]], $dia ?? $this->dia(-30), 'mae-'.(++$this->chaves)
        );
    }

    private function fBezerra(Animal $mae): string
    {
        return "A bezerra nº {$mae->id} não pode ser a mãe: é bezerra. Se ela já foi desmamada, registre a desmama antes.";
    }

    /** Um parto antigo da mãe pela porta dos fundos (o dado de antes da regra), para a mãe ter um parto perto de outro dia. */
    private function parto(Animal $mae, string $dia): void
    {
        $bezerro = Animal::create([
            'fazenda_id' => $this->fazenda, 'custo_aquisicao' => 0, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'bezerro',
            'tipo_origem' => 'nascido_na_fazenda', 'mae_id' => $mae->id, 'data_entrada' => $dia,
        ]);
        DB::table('nascimentos')->insert([
            'fazenda_id' => $this->fazenda, 'mae_id' => $mae->id, 'animal_ids' => json_encode([$bezerro->id]), 'mortos' => 0, 'modo' => 'um_a_um',
            'data_nascimento' => $dia, 'chave_idempotencia' => 'antigo-'.$bezerro->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ---- a bezerra (PA4, F5) ---------------------------------------------------------------

    public function test_a_bezerra_nao_pode_ser_a_mae_e_nada_e_gravado(): void
    {
        $bezerra = $this->animal(['categoria' => 'bezerro', 'raca' => 'Nelore']);
        $antes = $this->retrato();

        $this->recusado(fn () => $this->parir($bezerra), $this->fBezerra($bezerra));

        $this->assertSame($antes, $this->retrato(), 'nem animal, nem linha, nem evento');
    }

    public function test_a_bezerra_recusada_pela_api_e_422_sem_codigo(): void
    {
        $bezerra = $this->animal(['categoria' => 'bezerro']);

        $r = $this->withHeader('Authorization', "Bearer {$this->token}")->postJson('/api/nascimentos', [
            'fazenda_id' => $this->fazenda, 'modo' => 'um_a_um', 'data' => $this->dia(-10), 'chave_idempotencia' => 'bezerra-api',
            'filhotes' => [['mae_id' => $bezerra->id, 'sexo' => 'femea']],
        ]);

        $r->assertStatus(422);
        $this->assertSame($this->fBezerra($bezerra), $r->json('mensagem'));
    }

    public function test_a_bezerra_que_ja_foi_desmamada_vira_novilha_e_pode_ser_a_mae(): void
    {
        $novilha = $this->animal(['categoria' => 'jovem', 'raca' => 'Gir']);

        $r = $this->parir($novilha);

        $this->assertSame($novilha->id, $r['nascimento']->mae_id);
        $this->assertSame('jovem', Animal::find($novilha->id)->categoria, 'a mãe não muda de categoria');
    }

    public function test_a_vaca_adulta_passa(): void
    {
        $vaca = $this->animal(['categoria' => 'adulto']);

        $r = $this->parir($vaca);

        $this->assertSame($vaca->id, $r['nascimento']->mae_id);
    }

    public function test_a_bezerra_nao_e_mae_nem_do_nascido_morto(): void
    {
        $bezerra = $this->animal(['categoria' => 'bezerro']);

        $this->recusado(fn () => app(NascimentoService::class)->registrar(
            $this->bruno, $this->fazenda, [['mae_id' => $bezerra->id, 'nasceu_morto' => true]], $this->dia(-10), 'morto-da-bezerra'
        ), $this->fBezerra($bezerra));
    }

    // ---- o que não muda --------------------------------------------------------------------

    public function test_a_frase_do_macho_nao_muda(): void
    {
        $boi = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);

        $this->recusado(fn () => $this->parir($boi), "O boi nº {$boi->id} não pode ser a mãe: é macho.");
    }

    public function test_a_frase_da_a_sexar_nao_muda(): void
    {
        $a = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'adulto']);

        $this->recusado(fn () => $this->parir($a), "Informe o sexo do nº {$a->id} em Animais antes.");
    }

    public function test_a_mae_de_outra_fazenda_nao_muda(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $estranha = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 900, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'adulto']);

        $this->recusado(fn () => $this->parir($estranha), 'Uma ou mais mães informadas não pertencem a esta Fazenda.');
    }

    // ---- a ordem das recusas (DPA2): duas falhas em cada par vizinho -----------------------

    public function test_a_fazenda_vem_antes_da_a_sexar(): void
    {
        $outra = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $estranha = Animal::create(['fazenda_id' => $outra, 'custo_aquisicao' => 901, 'status' => 'ativo', 'sexo' => 'a_sexar', 'categoria' => 'bezerro']);

        $this->recusado(fn () => $this->parir($estranha), 'Uma ou mais mães informadas não pertencem a esta Fazenda.');
    }

    public function test_a_a_sexar_vem_antes_da_bezerra(): void
    {
        $a = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'bezerro']);

        $this->recusado(fn () => $this->parir($a), "Informe o sexo do nº {$a->id} em Animais antes.");
    }

    public function test_o_macho_vem_antes_da_bezerra(): void
    {
        $bezerro = $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro']);

        $this->recusado(fn () => $this->parir($bezerro), "O bezerro nº {$bezerro->id} não pode ser a mãe: é macho.");
    }

    public function test_a_bezerra_vem_antes_da_data_antes_da_chegada(): void
    {
        $bezerra = $this->animal(['categoria' => 'bezerro', 'data_entrada' => $this->dia(-5)]);

        $this->recusado(fn () => $this->parir($bezerra, $this->dia(-40)), $this->fBezerra($bezerra));
    }

    public function test_a_data_antes_da_chegada_vem_antes_do_intervalo(): void
    {
        // Só a data antes da chegada, para ler a frase de hoje.
        $sozinha = $this->animal(['data_entrada' => $this->dia(-5)]);
        $frase = $this->recusado(fn () => $this->parir($sozinha, $this->dia(-40)));

        // A mesma falha, e com um parto de 10 dias antes do lançado: a frase da chegada continua sendo a primeira.
        $com = $this->animal(['data_entrada' => $this->dia(-5)]);
        $this->parto($com, $this->dia(-50));

        $this->recusado(fn () => $this->parir($com, $this->dia(-40)), str_replace("nº {$sozinha->id} ", "nº {$com->id} ", $frase));
    }

    public function test_a_bezerra_vem_antes_do_intervalo(): void
    {
        $bezerra = $this->animal(['categoria' => 'bezerro']);
        $this->parto($bezerra, $this->dia(-100)); // um parto dado antes da regra

        $this->recusado(fn () => $this->parir($bezerra, $this->dia(-60)), $this->fBezerra($bezerra));
    }
}
