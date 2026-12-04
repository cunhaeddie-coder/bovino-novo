<?php

namespace Tests\Feature\VerticalPastagem;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalPastagem\Concerns\PreparaPiquetes;
use Tests\TestCase;

/**
 * DAp9 do PLAN.md (PG14): o piquete no resumo do animal, na lista e na ficha,
 * e os filtros `piquete_id` e `sem_piquete=1` do GET /api/animais.
 */
class LugarDoAnimalTest extends TestCase
{
    use PreparaPiquetes;
    use RefreshDatabase;

    private int $fazenda;

    private int $outraFazenda;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, , $this->token] = $this->fazendaComDono('Fazenda Alegria', 'jose@alegria.com');
        [$this->outraFazenda] = $this->fazendaComDono('Fazenda Vizinha', 'maria@vizinha.com');
    }

    private function lista(string $consulta = ''): array
    {
        return $this->como($this->token)->getJson("/api/animais?fazenda_id={$this->fazenda}".$consulta)->assertOk()->json('animais');
    }

    private function ids(array $animais): array
    {
        return collect($animais)->pluck('id')->sort()->values()->all();
    }

    public function test_a_lista_traz_o_piquete_de_cada_animal_ou_nulo(): void
    {
        $grota = $this->piquete($this->fazenda, 'Grota');
        $brejo = $this->piquete($this->fazenda, 'Brejo Alto');
        $naGrota = $this->animalEm($this->fazenda, $grota);
        $noBrejo = $this->animalEm($this->fazenda, $brejo);
        $solto = $this->animalEm($this->fazenda, null);

        $porId = collect($this->lista())->keyBy('id');

        $this->assertSame(['id' => $grota, 'nome' => 'Grota'], $porId[$naGrota]['piquete']);
        $this->assertSame(['id' => $brejo, 'nome' => 'Brejo Alto'], $porId[$noBrejo]['piquete']);
        $this->assertArrayHasKey('piquete', $porId[$solto]);
        $this->assertNull($porId[$solto]['piquete']);
    }

    public function test_a_lista_le_o_piquete_em_lote(): void
    {
        $a = $this->piquete($this->fazenda, 'Sede');
        $this->animalEm($this->fazenda, $a);
        $this->lista(); // aquece a sessão e o token
        DB::enableQueryLog();
        $this->lista();
        $consultasComUm = count(DB::getQueryLog());
        DB::disableQueryLog();

        $b = $this->piquete($this->fazenda, 'Curral Velho');
        foreach ([$a, $b, $a, $b, null] as $piquete) {
            $this->animalEm($this->fazenda, $piquete);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->lista();
        $consultasComSeis = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($consultasComUm, $consultasComSeis);
    }

    public function test_filtro_por_piquete_traz_so_os_ativos_dele(): void
    {
        $grota = $this->piquete($this->fazenda, 'Grota');
        $brejo = $this->piquete($this->fazenda, 'Brejo Alto');
        [$g1, $g2] = $this->animaisEm($this->fazenda, $grota, 2);
        $b1 = $this->animalEm($this->fazenda, $brejo);
        $this->animalEm($this->fazenda, null);
        $vendido = $this->animalEm($this->fazenda, $grota, ['status' => 'vendido', 'data_saida' => '2026-11-20']);

        $naGrota = $this->lista("&piquete_id={$grota}");
        $this->assertSame([$g1, $g2], $this->ids($naGrota));
        $this->assertNotContains($vendido, $this->ids($naGrota));
        $this->assertSame([$b1], $this->ids($this->lista("&piquete_id={$brejo}")));
    }

    public function test_piquete_de_outra_fazenda_devolve_a_lista_vazia(): void
    {
        $alheio = $this->piquete($this->outraFazenda, 'Pasto da Maria');
        $this->animaisEm($this->outraFazenda, $alheio, 2);
        $this->animalEm($this->fazenda, null);

        $this->assertSame([], $this->lista("&piquete_id={$alheio}"));
    }

    public function test_sem_piquete_traz_so_os_ativos_soltos_da_fazenda(): void
    {
        $grota = $this->piquete($this->fazenda, 'Grota');
        $this->animalEm($this->fazenda, $grota);
        [$s1, $s2, $s3] = $this->animaisEm($this->fazenda, null, 3);
        $morto = $this->animalEm($this->fazenda, null, ['status' => 'morto', 'data_saida' => '2026-11-02']);
        $this->animaisEm($this->outraFazenda, null, 4);

        $soltos = $this->lista('&sem_piquete=1');

        $this->assertSame([$s1, $s2, $s3], $this->ids($soltos));
        $this->assertNotContains($morto, $this->ids($soltos));
        $this->assertCount(4, $this->lista('&status=ativo'));
    }

    public function test_sem_piquete_zero_nao_filtra(): void
    {
        $grota = $this->piquete($this->fazenda, 'Grota');
        $a = $this->animalEm($this->fazenda, $grota);
        $b = $this->animalEm($this->fazenda, null);

        $this->assertSame([$a, $b], $this->ids($this->lista('&sem_piquete=0')));
    }

    public function test_piquete_arquivado_continua_aparecendo_no_animal_e_no_filtro(): void
    {
        $velho = $this->piquete($this->fazenda, 'Pasto Velho', ['arquivado_em' => now()]);
        $animal = $this->animalEm($this->fazenda, $velho);

        $porId = collect($this->lista())->keyBy('id');
        $this->assertSame(['id' => $velho, 'nome' => 'Pasto Velho'], $porId[$animal]['piquete']);
        $this->assertSame([$animal], $this->ids($this->lista("&piquete_id={$velho}")));
    }

    public function test_a_ficha_traz_o_piquete_do_animal_e_o_da_mae(): void
    {
        $sede = $this->piquete($this->fazenda, 'Sede');
        $maternidade = $this->piquete($this->fazenda, 'Maternidade');
        $mae = $this->animalEm($this->fazenda, $maternidade, ['nome' => 'Estrela']);
        $filho = $this->animalEm($this->fazenda, $sede, ['mae_id' => $mae]);

        $r = $this->como($this->token)->getJson("/api/animais/{$filho}?fazenda_id={$this->fazenda}")->assertOk();

        $r->assertJsonPath('animal.piquete', ['id' => $sede, 'nome' => 'Sede'])
            ->assertJsonPath('animal.mae.piquete', ['id' => $maternidade, 'nome' => 'Maternidade']);
    }

    public function test_a_ficha_do_animal_sem_piquete_traz_nulo(): void
    {
        $animal = $this->animalEm($this->fazenda, null);

        $r = $this->como($this->token)->getJson("/api/animais/{$animal}?fazenda_id={$this->fazenda}")->assertOk();

        $this->assertArrayHasKey('piquete', $r->json('animal'));
        $this->assertNull($r->json('animal.piquete'));
        $this->assertNull($r->json('animal.mae'));
    }

    public function test_a_ficha_do_animal_que_saiu_mostra_o_ultimo_piquete(): void
    {
        $pasto = $this->piquete($this->fazenda, 'Pasto da Beira');
        $animal = $this->animalEm($this->fazenda, $pasto);
        $this->sairDaFazenda([$animal], '2026-11-25');

        $r = $this->como($this->token)->getJson("/api/animais/{$animal}?fazenda_id={$this->fazenda}")->assertOk();

        $r->assertJsonPath('animal.status', 'vendido')
            ->assertJsonPath('animal.piquete', ['id' => $pasto, 'nome' => 'Pasto da Beira']);
    }

    public function test_o_resumo_de_quem_montou_traz_o_piquete(): void
    {
        $curral = $this->piquete($this->fazenda, 'Curral Novo');
        $vaca = $this->animalEm($this->fazenda, null, ['sexo' => 'femea', 'categoria' => 'adulto']);
        $rufiao = $this->animalEm($this->fazenda, $curral, ['sexo' => 'macho', 'categoria' => 'adulto']);
        DB::table('marcacoes_cio')->insert([
            'fazenda_id' => $this->fazenda, 'vaca_id' => $vaca, 'rufiao_id' => $rufiao, 'data_marcacao' => '2026-11-10',
            'chave_idempotencia' => 'cio-lugar', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $h = $this->como($this->token)->getJson("/api/animais/{$vaca}?fazenda_id={$this->fazenda}")->assertOk()->json('historico');

        $this->assertSame(['id' => $curral, 'nome' => 'Curral Novo'], $h[0]['quem_montou']['piquete']);
    }
}
