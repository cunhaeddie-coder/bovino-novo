<?php

namespace Tests\Feature\VerticalFazenda;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** DAr13: a migração do horário da fazenda sobe, desce e sobe, e para onde a escolha não se adivinha. */
class MigracaoHorarioDaFazendaTest extends TestCase
{
    use RefreshDatabase;

    private function migracao()
    {
        return require __DIR__.'/../../../database/migrations/2026_12_08_000001_horario_da_fazenda.php';
    }

    /** Gravada por `DB::table`: o `saving` do modelo poria o `fuso`, que com a migração desfeita não existe. */
    private function fazenda(string $nome, ?string $estado): int
    {
        return DB::table('fazendas')->insertGetId(['nome' => $nome, 'estado' => $estado, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_sobe_com_a_coluna_nao_nula(): void
    {
        $this->assertTrue(Schema::hasColumn('fazendas', 'fuso'));
        $colunas = collect(Schema::getColumns('fazendas'))->keyBy('name');
        $this->assertFalse($colunas['fuso']['nullable']);
        $this->assertSame('America/Sao_Paulo', DB::table('fazendas')->insertGetId(['nome' => 'X', 'created_at' => now(), 'updated_at' => now()]) ? DB::table('fazendas')->where('nome', 'X')->value('fuso') : null, 'o padrão é Brasília');
    }

    public function test_desce_sobe_e_da_o_horario_de_cada_fazenda(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        $this->assertFalse(Schema::hasColumn('fazendas', 'fuso'));

        $goias = $this->fazenda('Goiás', 'GO');
        $sul = $this->fazenda('Sul', 'MS');
        $acre = $this->fazenda('Acre', 'AC');
        $sem = $this->fazenda('Sem estado', null);

        $migracao->up();

        $esperado = [$goias => 'America/Sao_Paulo', $sul => 'America/Campo_Grande', $acre => 'America/Rio_Branco', $sem => 'America/Sao_Paulo'];
        foreach ($esperado as $id => $fuso) {
            $this->assertSame($fuso, DB::table('fazendas')->where('id', $id)->value('fuso'), "fazenda {$id}");
        }

        $migracao->down();
        $this->assertFalse(Schema::hasColumn('fazendas', 'fuso'));
        $this->assertSame(4, DB::table('fazendas')->count(), 'descer não apaga fazenda');

        $migracao->up();
        foreach ($esperado as $id => $fuso) {
            $this->assertSame($fuso, DB::table('fazendas')->where('id', $id)->value('fuso'), "fazenda {$id} de novo");
        }
    }

    public function test_com_fazenda_no_amazonas_para_sem_mudar_nada(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        $this->fazenda('Goiás', 'GO');
        $manaus = $this->fazenda('Manaus', 'AM');

        try {
            $migracao->up();
            $this->fail('devia parar');
        } catch (RuntimeException $e) {
            $this->assertSame("A fazenda {$manaus} tem o estado AM: informe o horário dela antes de migrar.", $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('fazendas', 'fuso'));
    }

    public function test_com_estado_fora_da_tabela_para_do_mesmo_jeito(): void
    {
        $migracao = $this->migracao();
        $migracao->down();
        $xx = $this->fazenda('Estranha', 'XX');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("A fazenda {$xx} tem o estado XX: informe o horário dela antes de migrar.");
        try {
            $migracao->up();
        } finally {
            $this->assertFalse(Schema::hasColumn('fazendas', 'fuso'));
        }
    }
}
