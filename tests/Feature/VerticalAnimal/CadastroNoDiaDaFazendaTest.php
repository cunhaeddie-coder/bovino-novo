<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TresHorarios;
use Tests\TestCase;

/** DAr12 (D2): a linha "cadastro" da ficha do animal fica no dia da fazenda, não no dia de UTC. */
class CadastroNoDiaDaFazendaTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function relogios(): array
    {
        return self::osQuatroRelogios();
    }

    #[DataProvider('relogios')]
    public function test_a_linha_cadastro_mostra_o_dia_de_cada_fazenda(string $instante, string $goias, string $ms, string $acre): void
    {
        $fazendas = $this->tresFazendas();
        $esperado = ['goias' => $goias, 'ms' => $ms, 'acre' => $acre];
        // custo e sexo diferentes em cada fazenda
        $custos = ['goias' => [2347, 'femea'], 'ms' => [1890, 'macho'], 'acre' => [3105, 'femea']];

        foreach ($esperado as $chave => $dia) {
            $fazenda = $fazendas[$chave]->id;
            $token = $fazendas['donos'][$chave]->createToken('teste')->plainTextToken;
            [$custo, $sexo] = $custos[$chave];
            $animal = Animal::create([
                'fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'sexo' => 'a_sexar',
            ]);

            $this->travelTo(Carbon::parse($instante, 'UTC'));
            $this->app['auth']->forgetGuards(); // o guard guarda o usuário da requisição anterior

            $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/animais/completar', [
                'fazenda_id' => $fazenda,
                'chave_idempotencia' => "cadastro-dia-{$chave}",
                'alteracoes' => [['animal_id' => $animal->id, 'sexo' => $sexo, 'categoria' => 'adulto']],
            ])->assertOk();

            $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/animais/{$animal->id}?fazenda_id={$fazenda}")
                ->assertOk()
                ->assertJsonPath('historico.0.tipo', 'cadastro')
                ->assertJsonPath('historico.0.data', $dia);
        }
    }
}
