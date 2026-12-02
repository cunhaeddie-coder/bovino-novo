<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Fazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * DA5 — sexo do animal: padrão "a sexar" no banco (INV-018) e guarda do
 * modelo que recusa valor fora de macho|femea|a_sexar.
 */
class AtributosDoAnimalTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista'])->id;
    }

    private function animal(array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 3150, 'status' => 'ativo',
        ]);
    }

    public function test_animal_sem_sexo_informado_e_a_sexar(): void
    {
        $animal = $this->animal();

        $this->assertSame('a_sexar', $animal->fresh()->sexo);
    }

    public function test_sexo_macho_femea_e_a_sexar_sao_aceitos(): void
    {
        $macho = $this->animal(['sexo' => 'macho', 'custo_aquisicao' => 4100]);
        $femea = $this->animal(['sexo' => 'femea', 'custo_aquisicao' => 3870]);
        $aSexar = $this->animal(['sexo' => 'a_sexar', 'custo_aquisicao' => 2960]);

        $this->assertSame('macho', $macho->fresh()->sexo);
        $this->assertSame('femea', $femea->fresh()->sexo);
        $this->assertSame('a_sexar', $aSexar->fresh()->sexo);
    }

    public function test_sexo_fora_dos_tres_e_recusado_ao_criar(): void
    {
        try {
            $this->animal(['sexo' => 'indefinido']);
            $this->fail('Sexo fora de macho|femea|a_sexar deveria ser recusado pelo modelo.');
        } catch (LogicException) {
            $this->assertSame(0, Animal::where('fazenda_id', $this->fazenda)->count());
        }
    }

    public function test_sexo_fora_dos_tres_e_recusado_ao_atualizar(): void
    {
        $animal = $this->animal(['sexo' => 'macho']);

        try {
            $animal->update(['sexo' => 'M']);
            $this->fail('Sexo fora de macho|femea|a_sexar deveria ser recusado pelo modelo.');
        } catch (LogicException) {
            $this->assertSame('macho', $animal->fresh()->sexo);
        }
    }

    public function test_sexo_vazio_nulo_ou_com_caixa_errada_e_recusado(): void
    {
        foreach (['', null, 'Macho'] as $invalido) {
            try {
                $this->animal(['sexo' => $invalido]);
                $this->fail('Sexo '.var_export($invalido, true).' deveria ser recusado.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Animal::where('fazenda_id', $this->fazenda)->count());
    }
}
