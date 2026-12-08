<?php

namespace Tests\Feature\VerticalAutenticacao;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O `eu` traz o estado e o horário de cada fazenda da pessoa (DAr13, FZ1). */
class EuComHorarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_eu_traz_o_estado_e_o_fuso_de_cada_fazenda(): void
    {
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $ms = Fazenda::create(['nome' => 'Fazenda Sul', 'estado' => 'MS']);
        $semEstado = Fazenda::create(['nome' => 'Sítio Sem Estado']);
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $ms->id, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $semEstado->id, 'papel' => 'gerente']);

        $token = $usuario->createToken('teste')->plainTextToken;
        $papeis = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/eu')
            ->assertStatus(200)
            ->json('usuario.papeis');

        $porFazenda = collect($papeis)->mapWithKeys(fn ($p) => [$p['fazenda']['nome'] => $p['fazenda']]);
        $this->assertSame('MS', $porFazenda['Fazenda Sul']['estado']);
        $this->assertSame('America/Campo_Grande', $porFazenda['Fazenda Sul']['fuso']);
        $this->assertNull($porFazenda['Sítio Sem Estado']['estado']);
        $this->assertSame('America/Sao_Paulo', $porFazenda['Sítio Sem Estado']['fuso']);
    }
}
