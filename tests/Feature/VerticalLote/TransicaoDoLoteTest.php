<?php

namespace Tests\Feature\VerticalLote;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AnimalCadastroService;
use App\Services\MorteService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Passo 0 da DA11 (T35): o código de antes do item 4 sobre o banco que a
 * migração 1 deixa (animal de lote COM custo próprio). Os valores são iguais
 * de propósito: é o formato que a migração grava, e o único em que a média do
 * lote (código antigo) e o custo do animal (PR 4) coincidem. O teste não
 * afirma nada das colunas do lote.
 */
class TransicaoDoLoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_animal_de_lote_com_custo_completa_vende_corrige_e_morre_sem_erro(): void
    {
        $fazenda = Fazenda::create(['nome' => 'Fazenda A', 'estado' => 'MT'])->id;
        $jose = Usuario::create(['nome' => 'José'])->id;
        Papel::create(['usuario_id' => $jose, 'fazenda_id' => $fazenda, 'papel' => 'dono']);

        $linha = ['fazenda_id' => $fazenda, 'created_at' => now(), 'updated_at' => now()];
        if (Schema::hasColumn('lotes', 'nome')) {
            $linha['nome'] = 'Lote 1';
        }
        if (Schema::hasColumn('lotes', 'qtd_animais')) {
            $linha['qtd_animais'] = 2;
        }
        if (Schema::hasColumn('lotes', 'custo_aquisicao')) {
            $linha['custo_aquisicao'] = 4000.00;
        }
        $lote = DB::table('lotes')->insertGetId($linha);
        [$a, $b] = array_map(fn () => DB::table('animais')->insertGetId([
            'fazenda_id' => $fazenda, 'lote_id' => $lote, 'custo_aquisicao' => 2000.00, 'status' => 'ativo',
            'created_at' => now(), 'updated_at' => now(),
        ]), [1, 2]);

        // Completar o sexo de um animal do lote.
        app(AnimalCadastroService::class)->completar($jose, $fazenda, [['animal_id' => $a, 'sexo' => 'macho']], 'completar-1');
        $this->assertSame('macho', Animal::find($a)->sexo);

        // Vender os dois.
        $vendas = app(VendaService::class);
        $venda = $vendas->registrar($jose, $fazenda, [$a, $b], 6000.00, '2026-12-01 10:00:00', 'venda-1')['venda'];
        $this->assertEqualsWithDelta(4000.00, (float) $venda->cpv, 0.01);

        // Corrigir devolvendo um: CPV de R$ 2.000,00 e o animal volta ao lote.
        $correcao = $vendas->corrigir($jose, $venda->id, [$b], 3000.00, 'correcao-1')['correcao'];
        $this->assertEqualsWithDelta(2000.00, (float) $correcao->cpv, 0.01);
        $devolvido = Animal::find($a);
        $this->assertSame('ativo', $devolvido->status);
        $this->assertSame($lote, $devolvido->lote_id);

        // Morte do animal devolvido.
        app(MorteService::class)->registrar($jose, $fazenda, [$a], 'desconhecida', '2026-12-02', 'morte-1');
        $this->assertSame('morto', Animal::find($a)->status);
    }
}
