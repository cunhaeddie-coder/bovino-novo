<?php

namespace Tests\Feature\VerticalCompraInsumo;

use App\Models\Fazenda;
use App\Models\Fornecedor;
use App\Models\Insumo;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\CompraInsumoService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * DA23, decisão 5: a compra de insumo trava os insumos que já existem num pedido só da
 * fazenda, em ordem de id, depois do fornecedor e antes de gravar a compra (a chave
 * estrangeira da compra já pega a trava compartilhada da fazenda). É a mesma ordem do
 * `DesfazerCompraInsumoService`. O deadlock em si se prova no MySQL (T44h, Ataque M).
 */
class OrdemDasTravasDaCompraDeInsumoTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_compra_trava_os_insumos_num_pedido_so_em_ordem_de_id_antes_do_primeiro_insert(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Sítio Alegria'])->id;
        $jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $jose, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $fornecedor = Fornecedor::create(['nome' => 'Marília', 'fazenda_dona_id' => $fazenda])->id;
        $menor = Insumo::create(['fazenda_id' => $fazenda, 'nome' => 'Sal Branco 25kg', 'unidade' => 'saco', 'quantidade' => 100, 'valor_referencia' => 5.10])->id;
        $maior = Insumo::create(['fazenda_id' => $fazenda, 'nome' => 'Fosbovi Advance 25kg', 'unidade' => 'frasco', 'quantidade' => 50, 'valor_referencia' => 9.75])->id;
        $this->assertLessThan($maior, $menor);

        $base = DB::transactionLevel();
        $lista = [];
        Event::listen(TransactionBeginning::class, function ($evento) use (&$lista, $base) {
            if ($evento->connection->transactionLevel() === $base + 1) {
                $lista = []; // só o que vem de dentro da transação da compra conta
            }
        });
        DB::listen(function ($consulta) use (&$lista) {
            $lista[] = ['sql' => strtolower($consulta->sql), 'bindings' => $consulta->bindings];
        });

        // Os itens vêm em ordem decrescente de id; quantidades e valores diferentes entre si.
        $resultado = app(CompraInsumoService::class)->registrar($jose, $fazenda, $fornecedor, [
            ['insumo_id' => $maior, 'quantidade' => 37, 'valor_unitario' => 8.40],
            ['insumo_id' => $menor, 'quantidade' => 12, 'valor_unitario' => 23.15],
        ], '2026-12-05', 'ordem-insumos');

        $this->assertFalse($resultado['reenvio_detectado']);

        $primeiroInsert = null;
        $leituras = [];
        foreach ($lista as $i => $consulta) {
            if ($primeiroInsert === null && str_starts_with($consulta['sql'], 'insert into')) {
                $primeiroInsert = $i;
            }
            if (str_starts_with($consulta['sql'], 'select') && str_contains($consulta['sql'], 'from "insumos"')) {
                $leituras[$i] = $consulta;
            }
        }
        $this->assertNotNull($primeiroInsert, 'a transação gravou');
        $this->assertCount(1, array_filter($leituras, fn ($i) => $i < $primeiroInsert, ARRAY_FILTER_USE_KEY), 'um pedido só de insumos antes do 1º insert');
        $this->assertSame([], array_values(array_filter(array_keys($leituras), fn ($i) => $i > $primeiroInsert)), 'nenhuma leitura de insumos depois do 1º insert');

        $pedido = $leituras[array_key_first($leituras)];
        $this->assertStringContainsString('"id" in (?, ?)', $pedido['sql']);
        $this->assertStringContainsString('order by "id" asc', $pedido['sql']);
        $this->assertSame([$fazenda, $menor, $maior], array_map('intval', $pedido['bindings']), 'a fazenda e os ids em ordem crescente');

        // Os saldos e o valor de referência continuam os de hoje.
        $this->assertEqualsWithDelta(112, (float) Insumo::find($menor)->quantidade, 0.001);
        $this->assertEqualsWithDelta(23.15, (float) Insumo::find($menor)->valor_referencia, 0.001);
        $this->assertEqualsWithDelta(87, (float) Insumo::find($maior)->quantidade, 0.001);
        $this->assertEqualsWithDelta(8.40, (float) Insumo::find($maior)->valor_referencia, 0.001);
        $this->assertEqualsWithDelta(37 * 8.40 + 12 * 23.15, (float) $resultado['valor_total'], 0.001);
    }
}
