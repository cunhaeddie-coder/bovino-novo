<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** DAr12 (D2): a linha "cadastro" da ficha do animal fica no dia da fazenda, não no dia de UTC. */
class CadastroNoDiaDaFazendaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function relogios(): array
    {
        return [
            'noite' => ['2026-12-08 02:30:00', '2026-12-07'],
            'madrugada' => ['2026-12-08 03:30:00', '2026-12-08'],
            'meio-dia' => ['2026-12-08 15:00:00', '2026-12-08'],
        ];
    }

    #[DataProvider('relogios')]
    public function test_a_linha_cadastro_mostra_o_dia_da_fazenda(string $instante, string $dia): void
    {
        $fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = Usuario::findOrFail($usuario->id)->createToken('teste')->plainTextToken;
        $animal = Animal::create([
            'fazenda_id' => $fazenda, 'lote_id' => null, 'custo_aquisicao' => 2347, 'status' => 'ativo', 'sexo' => 'a_sexar',
        ]);

        $this->travelTo(Carbon::parse($instante, 'UTC'));

        $this->withHeader('Authorization', "Bearer {$token}")->postJson('/api/animais/completar', [
            'fazenda_id' => $fazenda,
            'chave_idempotencia' => 'cadastro-dia-1',
            'alteracoes' => [['animal_id' => $animal->id, 'sexo' => 'femea', 'categoria' => 'adulto']],
        ])->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")->getJson("/api/animais/{$animal->id}?fazenda_id={$fazenda}")
            ->assertOk()
            ->assertJsonPath('historico.0.tipo', 'cadastro')
            ->assertJsonPath('historico.0.data', $dia);
    }
}
