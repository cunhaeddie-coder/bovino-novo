<?php

namespace Tests\Feature\VerticalConsumoInsumo;

use App\Models\ConsumoInsumo;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\ConsumoInsumoService;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * INV-028 (achado 2.3 da auditoria G4, E4-A0.02): o reenvio do uso de insumo
 * é reconhecido depois da trava do Insumo, antes da recusa pelo estoque. Com
 * 30 doses e 20 enviadas duas vezes com a mesma chave, o segundo envio é
 * reenvio, não "Só há 10 doses...".
 */
class ReenvioComEstoqueJustoTest extends TestCase
{
    use RefreshDatabase;

    public function test_reenvio_com_estoque_justo_devolve_o_registro_sem_efeito_duplicado(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $jose, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $insumo = Insumo::create(['fazenda_id' => $fazenda, 'nome' => 'Vacina Aftosa', 'quantidade' => 30])->id;
        $servico = app(ConsumoInsumoService::class);

        $primeiro = $servico->registrar($jose, $fazenda, $insumo, 20, '2026-01-01 09:00:00', 'uso-justo');
        $segundo = $servico->registrar($jose, $fazenda, $insumo, 20, '2026-01-01 09:00:00', 'uso-justo');

        $this->assertFalse($primeiro['reenvio_detectado']);
        $this->assertTrue($segundo['reenvio_detectado']);
        $this->assertSame($primeiro['consumo']->id, $segundo['consumo']->id);
        $this->assertEqualsWithDelta(20.0, (float) $segundo['consumo']->quantidade, 0.001);

        $this->assertEqualsWithDelta(10.0, (float) Insumo::find($insumo)->quantidade, 0.001);
        $this->assertSame(1, ConsumoInsumo::where('fazenda_id', $fazenda)->count());
        $this->assertSame(1, EventoDominio::where('fazenda_id', $fazenda)->where('tipo', 'consumo_insumo_registrado')->count());
    }

    /**
     * A corrida: o segundo envio já passou do começo e espera a trava do
     * Insumo; nesse intervalo o primeiro grava e libera. No SQLite não há
     * trava, então o "primeiro" é gravado logo antes da leitura do Insumo
     * dentro da transação do segundo. Antes do conserto: 422 "Só há 10...".
     */
    public function test_reenvio_que_espera_a_trava_recebe_o_registro_e_nao_a_recusa_do_estoque(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $jose, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $insumo = Insumo::create(['fazenda_id' => $fazenda, 'nome' => 'Vacina Aftosa', 'quantidade' => 30])->id;

        $vencedorGravou = false;
        DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $conexao) use (&$vencedorGravou, $fazenda, $insumo) {
            if ($vencedorGravou || $conexao->transactionLevel() < 1 || ! str_starts_with($query, 'select') || ! str_contains($query, 'from "insumos"')) {
                return;
            }
            $vencedorGravou = true;
            DB::table('consumos_insumo')->insert([
                'fazenda_id' => $fazenda, 'insumo_id' => $insumo, 'quantidade' => 20,
                'data_consumo' => '2026-01-01 09:00:00', 'chave_idempotencia' => 'uso-corrida',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('insumos')->where('id', $insumo)->update(['quantidade' => 10]);
        });

        $resposta = app(ConsumoInsumoService::class)->registrar($jose, $fazenda, $insumo, 20, '2026-01-01 09:00:00', 'uso-corrida');

        $this->assertTrue($vencedorGravou);
        $this->assertTrue($resposta['reenvio_detectado']);
        $this->assertEqualsWithDelta(10.0, (float) Insumo::find($insumo)->quantidade, 0.001);
        $this->assertSame(1, ConsumoInsumo::where('fazenda_id', $fazenda)->count());
    }
}
