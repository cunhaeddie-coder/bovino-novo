<?php

namespace Tests\Feature\VerticalEventoSaude;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Services\EventoSaudeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DAc8 (B9) — GET /api/eventos-saude traz, em cada evento, o insumo
 * {id, nome, unidade}, a quantidade do consumo e os animais inteiros
 * (também os que já saíram do rebanho).
 */
class ListaDeEventosSaudeTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $usuarioId;

    private int $fazenda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        $this->usuarioId = $usuario->id;
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function animal(array $extra): Animal
    {
        static $custo = 1500;
        $custo += 173;

        return Animal::create($extra + ['fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo']);
    }

    public function test_cada_evento_traz_insumo_unidade_quantidade_e_os_animais_inteiros(): void
    {
        $mimosa = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Nelore', 'nome' => 'Mimosa']);
        $faisca = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto', 'raca' => 'Gir', 'nome' => 'Faísca', 'funcao_reprodutiva' => 'rufiao']);
        $vendido = $this->animal(['sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Brahman']);
        $vacina = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vacina contra aftosa', 'quantidade' => 40, 'unidade' => 'dose']);
        $vermifugo = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Vermífugo', 'quantidade' => 25, 'unidade' => 'frasco']);
        $semUnidade = Insumo::create(['fazenda_id' => $this->fazenda, 'nome' => 'Sal antigo', 'quantidade' => 9]);

        $servico = app(EventoSaudeService::class);
        $e1 = $servico->registrar($this->usuarioId, $this->fazenda, [$mimosa->id, $faisca->id, $vendido->id], $vacina->id, 3, 'Vacinação contra aftosa', '2026-11-02 08:00:00', 'ev-1')['evento'];
        $e2 = $servico->registrar($this->usuarioId, $this->fazenda, [$mimosa->id], $vermifugo->id, 1.5, 'Vermifugação', '2026-11-20 08:00:00', 'ev-2')['evento'];
        $e3 = $servico->registrar($this->usuarioId, $this->fazenda, [$faisca->id], $semUnidade->id, 2, 'Suplemento', '2026-11-25 08:00:00', 'ev-3')['evento'];
        $vendido->update(['status' => 'vendido', 'data_saida' => '2026-11-28']);

        $r = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->getJson("/api/eventos-saude?fazenda_id={$this->fazenda}")->assertOk();

        $porId = collect($r->json('eventos'))->keyBy('id');
        $this->assertCount(3, $porId);

        $a = $porId[$e1->id];
        $this->assertSame($vacina->id, $a['insumo']['id']);
        $this->assertSame('Vacina contra aftosa', $a['insumo']['nome']);
        $this->assertSame('dose', $a['insumo']['unidade']);
        $this->assertSame('3.00', $a['quantidade']);
        $this->assertCount(3, $a['animais']);
        $animais = collect($a['animais'])->keyBy('id');
        $this->assertSame('Mimosa', $animais[$mimosa->id]['nome']);
        $this->assertSame('femea', $animais[$mimosa->id]['sexo']);
        $this->assertSame('Nelore', $animais[$mimosa->id]['raca']);
        $this->assertSame('rufiao', $animais[$faisca->id]['funcao_reprodutiva']);
        $this->assertSame('adulto', $animais[$faisca->id]['categoria']);
        $this->assertSame('vendido', $animais[$vendido->id]['status']);
        $this->assertNull($animais[$vendido->id]['nome']);
        $this->assertSame('jovem', $animais[$vendido->id]['categoria']);

        $b = $porId[$e2->id];
        $this->assertSame('frasco', $b['insumo']['unidade']);
        $this->assertSame('1.50', $b['quantidade']);
        $this->assertSame([$mimosa->id], collect($b['animais'])->pluck('id')->all());

        $c = $porId[$e3->id];
        $this->assertSame('Sal antigo', $c['insumo']['nome']);
        $this->assertNull($c['insumo']['unidade']);
        $this->assertSame('2.00', $c['quantidade']);
    }
}
