<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\ConfirmacaoPrenhez;
use App\Models\Fazenda;
use App\Support\ResumoDoAnimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * DAc2, migração B: nome, marca de reprodução e base do parto previsto.
 * Sobe, desce e sobe sem perder dados; a guarda do Animal pela tabela da DAc5.
 */
class MigracaoNomeFuncaoEBaseDoPartoTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_04_200002_animal_nome_funcao_e_base_do_parto.php';
    }

    private function animal(int $fazenda, array $extra = []): Animal
    {
        return Animal::create($extra + ['fazenda_id' => $fazenda, 'custo_aquisicao' => 1500, 'status' => 'ativo', 'sexo' => 'macho', 'categoria' => 'adulto']);
    }

    public function test_sobe_desce_e_sobe_sem_perder_animais_nem_prenhezes(): void
    {
        $m = $this->migracao();
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $vaca = $this->animal($fazenda, ['sexo' => 'femea', 'custo_aquisicao' => 3210.5]);
        $conf = ConfirmacaoPrenhez::create([
            'fazenda_id' => $fazenda, 'vaca_id' => $vaca->id, 'resultado' => 'positivo', 'tipo_exame' => 'toque',
            'data_confirmacao' => '2026-06-04', 'data_parto_estimada' => '2027-03-14', 'chave_idempotencia' => 'mig-b-1',
        ]);

        $m->down();
        $this->assertFalse(Schema::hasColumn('animais', 'nome'));
        $this->assertFalse(Schema::hasColumn('animais', 'funcao_reprodutiva'));
        $this->assertFalse(Schema::hasColumn('confirmacoes_prenhez', 'base_parto'));
        $this->assertFalse(Schema::hasColumn('confirmacoes_prenhez', 'data_base_parto'));
        $this->assertSame(1, DB::table('animais')->where('id', $vaca->id)->count());
        $this->assertSame(1, DB::table('confirmacoes_prenhez')->where('id', $conf->id)->count());

        $m->up();
        $this->assertTrue(Schema::hasColumns('animais', ['nome', 'funcao_reprodutiva']));
        $this->assertTrue(Schema::hasColumns('confirmacoes_prenhez', ['base_parto', 'data_base_parto']));
        $this->assertNull(DB::table('animais')->where('id', $vaca->id)->value('nome'));
        $this->assertNull(DB::table('animais')->where('id', $vaca->id)->value('funcao_reprodutiva'));
        $this->assertNull(DB::table('confirmacoes_prenhez')->where('id', $conf->id)->value('base_parto'));
        $this->assertSame('3210.50', Animal::find($vaca->id)->custo_aquisicao);
    }

    public function test_animais_antigos_ficam_sem_nome_e_sem_marca_e_o_nome_e_gravado(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $a = $this->animal($fazenda);
        $this->assertNull($a->fresh()->nome);
        $this->assertNull($a->fresh()->funcao_reprodutiva);

        $a->update(['nome' => 'Faísca', 'funcao_reprodutiva' => 'rufiao']);
        $this->assertSame('Faísca', $a->fresh()->nome);
        $this->assertSame('rufiao', $a->fresh()->funcao_reprodutiva);
    }

    public function test_guarda_aceita_as_combinacoes_da_tabela(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        foreach ([
            ['jovem', 'rufiao'], ['jovem', 'touro'], ['adulto', 'rufiao'], ['reprodutor', 'rufiao'],
        ] as [$categoria, $funcao]) {
            $a = $this->animal($fazenda, ['categoria' => $categoria, 'funcao_reprodutiva' => $funcao]);
            $this->assertSame($funcao, $a->fresh()->funcao_reprodutiva, "{$categoria}/{$funcao}");
        }
        // Sem marca vale em qualquer categoria, inclusive bezerro.
        $this->assertNull($this->animal($fazenda, ['categoria' => 'bezerro'])->fresh()->funcao_reprodutiva);
    }

    public function test_guarda_recusa_o_que_a_tabela_nao_permite(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $casos = [
            'bezerro rufião' => ['categoria' => 'bezerro', 'funcao_reprodutiva' => 'rufiao'],
            'sem categoria rufião' => ['categoria' => null, 'funcao_reprodutiva' => 'rufiao'],
            'adulto touro' => ['categoria' => 'adulto', 'funcao_reprodutiva' => 'touro'],
            'reprodutor touro' => ['categoria' => 'reprodutor', 'funcao_reprodutiva' => 'touro'],
            'fêmea rufião' => ['sexo' => 'femea', 'categoria' => 'adulto', 'funcao_reprodutiva' => 'rufiao'],
            'a sexar rufião' => ['sexo' => 'a_sexar', 'categoria' => 'adulto', 'funcao_reprodutiva' => 'rufiao'],
            'valor solto' => ['categoria' => 'adulto', 'funcao_reprodutiva' => 'boi'],
        ];
        foreach ($casos as $nome => $dados) {
            try {
                $this->animal($fazenda, $dados);
                $this->fail("{$nome} deveria ser recusado");
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, Animal::count());

        // Na atualização também: o boi adulto não vira touro.
        $boi = $this->animal($fazenda);
        $boi->funcao_reprodutiva = 'touro';
        try {
            $boi->save();
            $this->fail('adulto touro na atualização deveria ser recusado');
        } catch (LogicException) {
            $this->assertNull($boi->fresh()->funcao_reprodutiva);
        }
    }

    public function test_confirmacao_aceita_a_base_do_parto(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $vaca = $this->animal($fazenda, ['sexo' => 'femea']);
        $c = ConfirmacaoPrenhez::create([
            'fazenda_id' => $fazenda, 'vaca_id' => $vaca->id, 'resultado' => 'positivo', 'tipo_exame' => 'ultrassom',
            'data_confirmacao' => '2026-12-03', 'data_parto_estimada' => '2027-02-09',
            'base_parto' => 'cio', 'data_base_parto' => '2026-05-02', 'chave_idempotencia' => 'mig-b-2',
        ])->fresh();

        $this->assertSame('cio', $c->base_parto);
        $this->assertSame('2026-05-02', $c->data_base_parto->toDateString());
    }

    public function test_resumo_do_animal_tem_os_nove_campos(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $a = $this->animal($fazenda, ['nome' => 'Mimosa', 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Angus', 'funcao_reprodutiva' => 'touro', 'identificacao' => '6317']);

        $this->assertSame([
            'id' => $a->id, 'nome' => 'Mimosa', 'identificacao' => '6317', 'sexo' => 'macho', 'categoria' => 'jovem',
            'raca' => 'Angus', 'status' => 'ativo', 'funcao_reprodutiva' => 'touro',
            'piquete' => null,
        ], ResumoDoAnimal::de($a->fresh()), 'o piquete entra pela DAp9 da Pastagem, e a identificação pela E5-A1.01');
    }
}
