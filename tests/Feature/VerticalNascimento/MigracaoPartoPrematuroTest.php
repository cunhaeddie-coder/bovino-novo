<?php

namespace Tests\Feature\VerticalNascimento;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Item do parto (IPA-A3, DPA5): a migração `nascimentos.prematuro` sobe com `false` nos nascimentos que já existem, desce sem
 * perder nada quando nenhum parto é prematuro, PARA com uma frase quando há algum prematuro gravado (descer apagaria a marca) e sobe
 * de novo. Molde: `VerticalAnimal/MigracaoRebanhoEtapa4Test`. Escrito antes do código (IPA-A4): hoje falha porque o arquivo da
 * migração não existe.
 */
class MigracaoPartoPrematuroTest extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVO = '2026_12_18_100001_nascimento_prematuro.php';

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVO;
    }

    private function fazenda(): int
    {
        return DB::table('fazendas')->insertGetId(['nome' => 'Fazenda Boa Vista', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Um nascimento como o de antes do item: sem a coluna `prematuro` na lista (vale o padrão do banco). */
    private function nascimento(int $fazenda, string $chave, string $dia, int $mortos = 0): int
    {
        return DB::table('nascimentos')->insertGetId([
            'fazenda_id' => $fazenda, 'animal_ids' => json_encode([]), 'data_nascimento' => "{$dia} 08:00:00",
            'chave_idempotencia' => $chave, 'mortos' => $mortos, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function recusaDescer(): string
    {
        try {
            $this->migracao()->down();
            $this->fail('o down() devia parar');
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return '';
    }

    public function test_sobe_com_a_coluna_booleana_nao_nula_e_os_nascimentos_antigos_ficam_com_false(): void
    {
        $this->assertTrue(Schema::hasColumn('nascimentos', 'prematuro'));
        $coluna = collect(Schema::getColumns('nascimentos'))->firstWhere('name', 'prematuro');
        $this->assertNotNull($coluna);
        $this->assertFalse($coluna['nullable'], 'a coluna não aceita nulo');

        // O ciclo: desce com a coluna sem uso, grava nascimentos "de antes" e sobe: todos ficam com false.
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('nascimentos', 'prematuro'));
        $fazenda = $this->fazenda();
        $a = $this->nascimento($fazenda, 'n-antigo-1', '2026-11-03');
        $b = $this->nascimento($fazenda, 'n-antigo-2', '2026-11-27', 1);

        $this->migracao()->up();

        $this->assertTrue(Schema::hasColumn('nascimentos', 'prematuro'));
        foreach ([$a, $b] as $id) {
            $this->assertSame(0, (int) DB::table('nascimentos')->where('id', $id)->value('prematuro'), 'o nascimento antigo não é prematuro');
        }
        $this->assertSame(1, (int) DB::table('nascimentos')->where('id', $b)->value('mortos'), 'o resto da linha não muda');
    }

    public function test_o_padrao_do_banco_e_false_e_nulo_e_recusado(): void
    {
        $this->assertTrue(Schema::hasColumn('nascimentos', 'prematuro'));
        $fazenda = $this->fazenda();
        $id = $this->nascimento($fazenda, 'n-padrao', '2026-10-12');
        $this->assertSame(0, (int) DB::table('nascimentos')->where('id', $id)->value('prematuro'));

        $this->expectException(QueryException::class);
        DB::table('nascimentos')->insert([
            'fazenda_id' => $fazenda, 'animal_ids' => json_encode([]), 'data_nascimento' => '2026-10-20 08:00:00',
            'chave_idempotencia' => 'n-nulo', 'prematuro' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_desce_sem_nenhum_prematuro_e_nao_perde_nada(): void
    {
        $fazenda = $this->fazenda();
        $a = $this->nascimento($fazenda, 'n-1', '2026-09-14', 2);
        $b = $this->nascimento($fazenda, 'n-2', '2026-10-30');

        $this->migracao()->down();

        $this->assertFalse(Schema::hasColumn('nascimentos', 'prematuro'));
        $this->assertSame(2, DB::table('nascimentos')->count());
        $this->assertSame(2, (int) DB::table('nascimentos')->where('id', $a)->value('mortos'));
        $this->assertSame('2026-10-30', substr((string) DB::table('nascimentos')->where('id', $b)->value('data_nascimento'), 0, 10));
        $this->assertTrue(Schema::hasColumns('nascimentos', ['mae_id', 'mortos', 'modo']), 'as colunas anteriores continuam');
    }

    public function test_o_down_para_com_um_prematuro_gravado_sem_apagar_nada_e_desce_quando_ele_sai(): void
    {
        $fazenda = $this->fazenda();
        $comum = $this->nascimento($fazenda, 'n-comum', '2026-08-09');
        $prematuro = $this->nascimento($fazenda, 'n-prematuro', '2026-11-21', 1);
        DB::table('nascimentos')->where('id', $prematuro)->update(['prematuro' => true]);

        $frase = $this->recusaDescer();

        $this->assertStringStartsWith('Não dá para descer: ', $frase);
        $this->assertStringContainsString('prematuro', $frase);
        $this->assertStringContainsString('Nada foi apagado.', $frase);
        $this->assertTrue(Schema::hasColumn('nascimentos', 'prematuro'), 'a coluna continua');
        $this->assertSame(2, DB::table('nascimentos')->count());
        $this->assertSame(1, (int) DB::table('nascimentos')->where('id', $prematuro)->value('prematuro'), 'a marca continua');
        $this->assertSame(0, (int) DB::table('nascimentos')->where('id', $comum)->value('prematuro'));

        // O controle: sem o prematuro, a mesma base desce.
        DB::table('nascimentos')->where('id', $prematuro)->update(['prematuro' => false]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('nascimentos', 'prematuro'));
        $this->assertSame(2, DB::table('nascimentos')->count());
    }

    public function test_sobe_de_novo_depois_de_descer_e_a_marca_nova_vale(): void
    {
        $fazenda = $this->fazenda();
        $this->nascimento($fazenda, 'n-antes', '2026-07-05');

        $this->migracao()->down();
        $this->migracao()->up();
        $this->migracao()->down();
        $this->migracao()->up();

        $this->assertTrue(Schema::hasColumn('nascimentos', 'prematuro'));
        $id = $this->nascimento($fazenda, 'n-depois', '2026-12-02');
        DB::table('nascimentos')->where('id', $id)->update(['prematuro' => true]);
        $this->assertSame(1, (int) DB::table('nascimentos')->where('id', $id)->value('prematuro'));
        $this->assertSame(0, (int) DB::table('nascimentos')->where('nascimentos.id', '!=', $id)->value('prematuro'));
    }
}
