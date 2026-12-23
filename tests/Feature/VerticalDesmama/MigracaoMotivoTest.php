<?php

namespace Tests\Feature\VerticalDesmama;

use App\Models\Desmama;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\VerticalConfiguracoes\Concerns\PreparaMigracaoDaEtapa5;
use Tests\TestCase;

/** E5-A2.06: o motivo da desmama. */
class MigracaoMotivoTest extends TestCase
{
    use PreparaMigracaoDaEtapa5, RefreshDatabase;

    private const MIGRACAO = '2026_12_23_520006_motivo_da_desmama';

    /** @param  array<string, mixed>  $extra */
    private function desmama(int $fazenda, int $usuario, string $chave, array $extra = []): int
    {
        return DB::table('desmamas')->insertGetId($extra + [
            'fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'dia' => '2026-12-20', 'animal_ids' => json_encode([7, 9]),
            'valores' => json_encode([]), 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_desce_e_sobe_com_a_desmama_gravada_que_fica_sem_motivo(): void
    {
        $id = $this->desmama($this->fazenda(), $this->usuario(), 'd-1');

        $this->migracao(self::MIGRACAO)->down();
        $this->assertFalse(Schema::hasColumn('desmamas', 'motivo'));
        $this->assertSame('d-1', $this->linha($id, 'desmamas')->chave_idempotencia);
        $this->migracao(self::MIGRACAO)->up();

        $this->assertNull($this->linha($id, 'desmamas')->motivo);
        $this->assertSame('[7,9]', $this->linha($id, 'desmamas')->animal_ids);
    }

    public function test_o_modelo_grava_o_motivo_e_o_down_para(): void
    {
        Desmama::create([
            'fazenda_id' => $this->fazenda(), 'usuario_id' => $this->usuario(), 'dia' => '2026-12-21', 'animal_ids' => [3],
            'valores' => [], 'chave_idempotencia' => 'd-2', 'motivo' => 'Desmama precoce pela seca',
        ]);

        $this->assertSame('Desmama precoce pela seca', Desmama::sole()->motivo);
        $this->recusaDescer(self::MIGRACAO, '1 desmama(s)');
        $this->assertSame('Desmama precoce pela seca', Desmama::sole()->motivo);
    }
}
