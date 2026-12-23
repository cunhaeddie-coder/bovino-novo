<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\InformacaoDeIdade;
use App\Models\InformacaoIdadeAnimal;
use App\Support\TabelasDaFazenda;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.05: a idade informada (a operação e os animais), imutável. */
class MigracaoIdadesInformadasTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520005_idades_informadas';

    private function animal(int $fazenda): int
    {
        return Animal::create(['fazenda_id' => $fazenda, 'custo_aquisicao' => 1500, 'status' => 'ativo', 'tipo_origem' => 'comprado'])->id;
    }

    private function informacao(int $fazenda, int $usuario, string $chave, string $origem = 'informar'): InformacaoDeIdade
    {
        return InformacaoDeIdade::create(['fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'origem' => $origem, 'dia' => '2026-12-23', 'chave_idempotencia' => $chave]);
    }

    public function test_sobe_desce_e_sobe_com_animal_gravado(): void
    {
        $fazenda = $this->fazenda();
        $animal = $this->animal($fazenda);

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasTable('informacoes_de_idade'));
        $this->assertFalse(Schema::hasTable('informacao_idade_animais'));
        $this->migracao(self::MIGRACAO)->up();

        $this->assertTrue(Schema::hasColumns('informacoes_de_idade', ['fazenda_id', 'usuario_id', 'origem', 'dia', 'chave_idempotencia']));
        $this->assertTrue(Schema::hasColumns('informacao_idade_animais', ['informacao_id', 'animal_id', 'nascimento_estimado', 'nascimento_antes']));
        $this->assertSame('comprado', Animal::findOrFail($animal)->tipo_origem);
        $this->assertArrayHasKey('informacoes_de_idade', TabelasDaFazenda::REGISTROS);
    }

    public function test_grava_os_animais_e_o_banco_recusa_a_chave_e_o_animal_repetidos(): void
    {
        $fazenda = $this->fazenda();
        $usuario = $this->usuario();
        $animal = $this->animal($fazenda);
        $informacao = $this->informacao($fazenda, $usuario, 'i-1');
        $informacao->animais()->create(['animal_id' => $animal, 'nascimento_estimado' => '2025-03-01', 'nascimento_antes' => '2025-04-05']);

        $linha = InformacaoIdadeAnimal::sole();
        $this->assertSame(['2025-03-01', '2025-04-05'], [$linha->nascimento_estimado->format('Y-m-d'), $linha->nascimento_antes->format('Y-m-d')]);

        foreach ([
            'a chave repetida na fazenda' => fn () => $this->informacao($fazenda, $usuario, 'i-1'),
            'o animal repetido na operação' => fn () => $informacao->animais()->create(['animal_id' => $animal, 'nascimento_estimado' => '2025-01-01']),
        ] as $caso => $acao) {
            try {
                $acao();
                $this->fail("o banco devia recusar {$caso}");
            } catch (QueryException) {
                $this->assertSame(1, InformacaoIdadeAnimal::count(), $caso);
            }
        }
    }

    public function test_os_dois_modelos_sao_imutaveis_e_a_origem_e_da_lista(): void
    {
        $fazenda = $this->fazenda();
        $usuario = $this->usuario();
        $informacao = $this->informacao($fazenda, $usuario, 'i-1', 'compra');
        $linha = $informacao->animais()->create(['animal_id' => $this->animal($fazenda), 'nascimento_estimado' => '2025-03-01']);

        foreach ([
            'mudar a operação' => fn () => $informacao->update(['origem' => 'troca']),
            'apagar a operação' => fn () => $informacao->delete(),
            'mudar o animal' => fn () => $linha->update(['nascimento_estimado' => '2024-01-01']),
            'apagar o animal' => fn () => $linha->delete(),
            'origem fora da lista' => fn () => $this->informacao($fazenda, $usuario, 'i-2', 'outra'),
        ] as $caso => $acao) {
            try {
                $acao();
                $this->fail("devia recusar: {$caso}");
            } catch (LogicException) {
                $this->assertSame(1, InformacaoDeIdade::count(), $caso);
                $this->assertSame(1, InformacaoIdadeAnimal::count(), $caso);
            }
        }
    }

    public function test_o_down_para_com_idade_informada(): void
    {
        $this->informacao($this->fazenda(), $this->usuario(), 'i-1');
        $this->recusaDescer(self::MIGRACAO, '1 idade(s)');
        $this->assertSame(1, InformacaoDeIdade::count());
    }
}
