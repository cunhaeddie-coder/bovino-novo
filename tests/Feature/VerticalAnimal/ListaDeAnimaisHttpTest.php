<?php

namespace Tests\Feature\VerticalAnimal;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA7 e DA12 — GET /api/animais com sexo, filtros sexo / pendente=1 /
 * categoria exata pelo código (sem = nula), resumo `pendencias`, e
 * GET /api/animais/racas.
 */
class ListaDeAnimaisHttpTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $fazenda;

    private int $outraFazenda;

    private int $custo = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria'])->id;
        $this->outraFazenda = Fazenda::create(['nome' => 'Fazenda Vizinha'])->id;
        $usuario = app(AuthService::class)->registrar('José', 'jose@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->token = Usuario::where('email', 'jose@fazenda.com')->firstOrFail()->createToken('teste')->plainTextToken;
    }

    private function auth(): self
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}");
    }

    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        $this->custo += 137;

        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $this->custo, 'status' => 'ativo',
        ]);
    }

    private function ids($resposta): array
    {
        return collect($resposta->json('animais'))->pluck('id')->sort()->values()->all();
    }

    public function test_cada_animal_da_lista_traz_o_sexo(): void
    {
        $macho = $this->animal(['sexo' => 'macho', 'categoria' => 'adulto']);
        $padrao = $this->animal();

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();

        $porId = collect($resposta->json('animais'))->keyBy('id');
        $this->assertSame('macho', $porId[$macho->id]['sexo']);
        $this->assertSame('a_sexar', $porId[$padrao->id]['sexo']);
    }

    public function test_filtro_por_sexo(): void
    {
        $macho = $this->animal(['sexo' => 'macho']);
        $femea = $this->animal(['sexo' => 'femea']);
        $this->animal(['sexo' => 'a_sexar']);

        $this->assertSame([$macho->id], $this->ids($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&sexo=macho")->assertOk()));
        $this->assertSame([$femea->id], $this->ids($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&sexo=femea")->assertOk()));
    }

    public function test_filtro_por_sexo_a_sexar(): void
    {
        $this->animal(['sexo' => 'macho']);
        $a = $this->animal(['sexo' => 'a_sexar']);
        $b = $this->animal();

        $this->assertSame([$a->id, $b->id], $this->ids($this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&sexo=a_sexar")->assertOk()));
    }

    public function test_sexo_invalido_no_filtro_e_recusado(): void
    {
        $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&sexo=indefinido")->assertStatus(422);
    }

    public function test_pendente_traz_so_ativos_a_sexar_ou_sem_categoria(): void
    {
        $semSexo = $this->animal(['sexo' => 'a_sexar', 'categoria' => 'adulto']);
        $semCategoria = $this->animal(['sexo' => 'femea', 'categoria' => null]);
        $semAmbos = $this->animal(['sexo' => 'a_sexar', 'categoria' => null]);
        $this->animal(['sexo' => 'macho', 'categoria' => 'jovem']);
        $this->animal(['sexo' => 'a_sexar', 'categoria' => null, 'status' => 'vendido']);
        $this->animal(['sexo' => 'a_sexar', 'categoria' => null], $this->outraFazenda);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&pendente=1")->assertOk();

        $this->assertSame([$semSexo->id, $semCategoria->id, $semAmbos->id], $this->ids($resposta));
    }

    public function test_categoria_e_filtro_exato_pelo_codigo(): void
    {
        $adulto = $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);
        // por trecho, "adulto" casaria com este; pelo código exato, não.
        $this->animal(['sexo' => 'femea', 'categoria' => 'adulto_velho']);
        $this->animal(['sexo' => 'macho', 'categoria' => 'reprodutor']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&categoria=adulto")->assertOk();

        $this->assertSame([$adulto->id], $this->ids($resposta));
    }

    public function test_categoria_sem_traz_os_de_categoria_nula(): void
    {
        $semUm = $this->animal(['sexo' => 'macho', 'categoria' => null]);
        $semDois = $this->animal(['sexo' => 'femea', 'categoria' => null]);
        $this->animal(['sexo' => 'macho', 'categoria' => 'bezerro']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&categoria=sem")->assertOk();

        $this->assertSame([$semUm->id, $semDois->id], $this->ids($resposta));
    }

    public function test_raca_continua_por_trecho(): void
    {
        $angus = $this->animal(['sexo' => 'macho', 'raca' => 'Angus Preto']);
        $this->animal(['sexo' => 'macho', 'raca' => 'Nelore']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&raca=Angus")->assertOk();

        $this->assertSame([$angus->id], $this->ids($resposta));
    }

    public function test_resumo_de_pendencias_conta_ativos_da_fazenda_e_ignora_os_filtros(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->animal(['sexo' => 'a_sexar', 'categoria' => 'jovem']);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->animal(['sexo' => 'macho', 'categoria' => null]);
        }
        $this->animal(['sexo' => 'a_sexar', 'categoria' => null]);          // conta nos dois
        $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);         // sem pendência
        $this->animal(['sexo' => 'a_sexar', 'categoria' => null, 'status' => 'vendido']);
        $this->animal(['sexo' => 'a_sexar', 'categoria' => null], $this->outraFazenda);

        $semFiltro = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();
        $comFiltro = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}&sexo=femea&status=ativo")->assertOk();

        $this->assertEquals(['a_sexar' => 4, 'sem_categoria' => 3, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $semFiltro->json('pendencias'));
        $this->assertEquals(['a_sexar' => 4, 'sem_categoria' => 3, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $comFiltro->json('pendencias'));
        $this->assertCount(1, $comFiltro->json('animais'));
    }

    public function test_resumo_zerado_quando_nao_ha_pendencia(): void
    {
        $this->animal(['sexo' => 'femea', 'categoria' => 'adulto']);

        $resposta = $this->auth()->getJson("/api/animais?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertEquals(['a_sexar' => 0, 'sem_categoria' => 0, 'valor_de_desmama' => 0, 'sugestoes' => [], 'sugestoes_de_idade' => []], $resposta->json('pendencias'));
    }

    public function test_lista_de_outra_fazenda_segue_recusada(): void
    {
        $this->auth()->getJson("/api/animais?fazenda_id={$this->outraFazenda}&pendente=1")->assertStatus(422);
    }

    // ---- GET /api/animais/racas (DA12) ----

    public function test_racas_so_da_fazenda_sem_repetir_por_caixa_e_mais_usadas_primeiro(): void
    {
        foreach (['Nelore', 'nelore', 'NELORE', 'Nelore', 'nelore'] as $raca) {
            $this->animal(['sexo' => 'macho', 'raca' => $raca]);
        }
        foreach (['Angus', 'angus', 'Angus'] as $raca) {
            $this->animal(['sexo' => 'femea', 'raca' => $raca]);
        }
        $this->animal(['sexo' => 'femea', 'raca' => 'Girolando']);
        // qualquer situação conta: o vendido também é raça já usada pela fazenda
        $this->animal(['sexo' => 'macho', 'raca' => 'Brahman', 'status' => 'vendido']);
        // sem raça e de outra fazenda não entram
        $this->animal(['sexo' => 'macho', 'raca' => null]);
        for ($i = 0; $i < 4; $i++) {
            $this->animal(['sexo' => 'macho', 'raca' => 'Guzerá'], $this->outraFazenda);
        }

        $resposta = $this->auth()->getJson("/api/animais/racas?fazenda_id={$this->fazenda}")->assertOk();

        $racas = $resposta->json('racas');
        $minusculas = array_map('mb_strtolower', $racas);
        $this->assertCount(4, $racas);
        $this->assertSame(['nelore', 'angus'], array_slice($minusculas, 0, 2));
        $this->assertEqualsCanonicalizing(['nelore', 'angus', 'girolando', 'brahman'], $minusculas);
        $this->assertNotContains('Guzerá', $racas);
    }

    public function test_racas_vem_limitadas_a_30(): void
    {
        for ($i = 1; $i <= 33; $i++) {
            $this->animal(['sexo' => 'macho', 'raca' => sprintf('Raça %02d', $i)]);
        }
        $this->animal(['sexo' => 'macho', 'raca' => 'Raça 33']);
        $this->animal(['sexo' => 'macho', 'raca' => 'Raça 33']);

        $resposta = $this->auth()->getJson("/api/animais/racas?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertCount(30, $resposta->json('racas'));
        $this->assertSame('Raça 33', $resposta->json('racas.0'));
    }

    public function test_racas_de_fazenda_sem_animal_vem_vazio(): void
    {
        $resposta = $this->auth()->getJson("/api/animais/racas?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertSame([], $resposta->json('racas'));
    }

    public function test_racas_de_outra_fazenda_e_recusada(): void
    {
        $this->animal(['raca' => 'Guzerá'], $this->outraFazenda);

        $this->auth()->getJson("/api/animais/racas?fazenda_id={$this->outraFazenda}")->assertStatus(422);
    }

    public function test_racas_sem_token_retorna_401(): void
    {
        $this->getJson("/api/animais/racas?fazenda_id={$this->fazenda}")->assertStatus(401);
    }
}
