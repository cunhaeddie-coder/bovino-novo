<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\AnimalCadastroHistorico;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\TransferenciaFazendaService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * DA7 / T11: sexo do animal (padrão "a sexar" no banco), trilha do cadastro
 * e a cópia do sexo na Transferência entre fazendas.
 */
class MigracaoSexoTest extends TestCase
{
    use RefreshDatabase;

    private function migracao(string $nome)
    {
        return require __DIR__.'/../../../database/migrations/'.$nome.'.php';
    }

    private function animal(int $fazenda, array $extra = []): Animal
    {
        return Animal::create($extra + ['fazenda_id' => $fazenda, 'custo_aquisicao' => 1000, 'status' => 'ativo']);
    }

    public function test_sexo_sobe_desce_e_sobe_sem_perder_animais(): void
    {
        $m = $this->migracao('2026_12_02_110001_alter_animais_add_sexo');
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $a = $this->animal($fazenda, ['custo_aquisicao' => 1234.5])->id;

        $m->down();
        $this->assertFalse(Schema::hasColumn('animais', 'sexo'));
        $this->assertSame(1, DB::table('animais')->where('id', $a)->count());

        $m->up();
        $this->assertTrue(Schema::hasColumn('animais', 'sexo'));
        $this->assertSame('a_sexar', DB::table('animais')->where('id', $a)->value('sexo'));
    }

    public function test_historico_sobe_desce_e_sobe(): void
    {
        $m = $this->migracao('2026_12_02_110002_create_animal_cadastro_historico_table');
        $this->assertTrue(Schema::hasTable('animal_cadastro_historico'));

        $m->down();
        $this->assertFalse(Schema::hasTable('animal_cadastro_historico'));

        $m->up();
        $this->assertTrue(Schema::hasTable('animal_cadastro_historico'));
        $this->assertTrue(Schema::hasColumns('animal_cadastro_historico', ['fazenda_id', 'usuario_id', 'alteracoes', 'chave_idempotencia']));
    }

    public function test_animal_sem_sexo_informado_nasce_a_sexar(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $animal = $this->animal($fazenda);

        $this->assertSame('a_sexar', $animal->fresh()->sexo);
        $this->assertSame(Animal::SEXO_A_SEXAR, 'a_sexar');
        $this->assertSame(Animal::SEXO_MACHO, 'macho');
        $this->assertSame(Animal::SEXO_FEMEA, 'femea');
    }

    public function test_sexo_valido_e_gravado_e_fora_dos_tres_e_recusado(): void
    {
        $fazenda = Fazenda::create(['nome' => 'A'])->id;
        $macho = $this->animal($fazenda, ['sexo' => 'macho']);
        $femea = $this->animal($fazenda, ['sexo' => 'femea']);
        $this->assertSame('macho', $macho->fresh()->sexo);
        $this->assertSame('femea', $femea->fresh()->sexo);

        try {
            $this->animal($fazenda, ['sexo' => 'M']);
            $this->fail('criar com sexo inválido deveria ser recusado');
        } catch (LogicException) {
            $this->assertSame(2, Animal::count());
        }

        $macho->sexo = 'touro';
        try {
            $macho->save();
            $this->fail('atualizar com sexo inválido deveria ser recusado');
        } catch (LogicException) {
            $this->assertSame('macho', $macho->fresh()->sexo);
        }
    }

    public function test_historico_guarda_a_trilha_e_a_chave_e_unica_por_fazenda(): void
    {
        $f1 = Fazenda::create(['nome' => 'A'])->id;
        $f2 = Fazenda::create(['nome' => 'B'])->id;
        $u = Usuario::create(['nome' => 'José'])->id;

        $h = AnimalCadastroHistorico::create([
            'fazenda_id' => $f1, 'usuario_id' => $u, 'chave_idempotencia' => 'k-1',
            'alteracoes' => [['animal_id' => 158, 'antes' => ['sexo' => 'a_sexar'], 'depois' => ['sexo' => 'macho']]],
        ]);
        $this->assertSame('macho', $h->fresh()->alteracoes[0]['depois']['sexo']);

        // A mesma chave em outra fazenda vale; na mesma, não.
        AnimalCadastroHistorico::create(['fazenda_id' => $f2, 'usuario_id' => $u, 'chave_idempotencia' => 'k-1', 'alteracoes' => []]);
        $this->expectException(QueryException::class);
        AnimalCadastroHistorico::create(['fazenda_id' => $f1, 'usuario_id' => $u, 'chave_idempotencia' => 'k-1', 'alteracoes' => []]);
    }

    public function test_transferencia_copia_o_sexo_de_cada_animal(): void
    {
        $titular = Titular::create(['documento' => '11222333000181', 'tipo_documento' => 'cnpj']);
        $origem = Fazenda::create(['nome' => 'Origem', 'titular_id' => $titular->id])->id;
        $destino = Fazenda::create(['nome' => 'Destino', 'titular_id' => $titular->id])->id;
        $u = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $u, 'fazenda_id' => $origem, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $u, 'fazenda_id' => $destino, 'papel' => 'dono']);

        $macho = $this->animal($origem, ['sexo' => 'macho', 'custo_aquisicao' => 1700]);
        $femea = $this->animal($origem, ['sexo' => 'femea', 'custo_aquisicao' => 2300]);
        $semSexo = $this->animal($origem, ['custo_aquisicao' => 900]);

        $r = app(TransferenciaFazendaService::class)->transferir($u, $origem, $destino, [$macho->id, $femea->id, $semSexo->id], 'chave-sexo');

        $sexos = collect($r['animais_destino'])->map(fn ($a) => $a->fresh())->keyBy(fn ($a) => (int) $a->custo_aquisicao)->map->sexo;
        $this->assertSame('macho', $sexos[1700]);
        $this->assertSame('femea', $sexos[2300]);
        $this->assertSame('a_sexar', $sexos[900]);
    }
}
