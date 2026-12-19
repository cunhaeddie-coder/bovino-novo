<?php

namespace Tests\Feature\VerticalFreteLogistica;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 6 (E4-A6.02, DE14): a migração do pedido de frete e do motorista sobe, desce e sobe; o down() que perderia um fato
 * PARA, sem apagar nada. A prova no MySQL (MF6, com os dados) fica no laboratório. Molde: `VerticalGta/MigracaoSeparacaoEGtaTest`.
 */
class MigracaoPedidoDeFreteTest extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVO = '2026_12_19_300001_pedido_de_frete_e_motorista.php';

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVO;
    }

    private function agora(): array
    {
        return ['created_at' => now(), 'updated_at' => now()];
    }

    private function fazenda(): int
    {
        return DB::table('fazendas')->insertGetId(['nome' => 'Fazenda Boa Vista'] + $this->agora());
    }

    private function ordem(int $fazenda, string $chave, array $mais = []): int
    {
        return DB::table('ordens_frete')->insertGetId(['fazenda_id' => $fazenda, 'status' => 'aguardando_lance', 'chave_idempotencia' => $chave] + $mais + $this->agora());
    }

    private function motorista(string $nome, array $mais = []): int
    {
        $usuario = DB::table('usuarios')->insertGetId(['nome' => $nome] + $this->agora());

        return DB::table('motoristas')->insertGetId(['usuario_id' => $usuario, 'documento' => '52998224725', 'status' => 'aprovado'] + $mais + $this->agora());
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

    public function test_sobe_com_as_colunas_novas_nulas_e_o_indice_unico_do_lance_pendente(): void
    {
        foreach (['origem_cidade', 'destino_uf', 'cabecas', 'data_desejada', 'feito_em', 'embarque', 'telefone_contato'] as $c) {
            $this->assertTrue(Schema::hasColumn('ordens_frete', $c), "ordens_frete.{$c}");
            $this->assertTrue(collect(Schema::getColumns('ordens_frete'))->firstWhere('name', $c)['nullable'], "{$c} aceita nulo");
        }
        foreach (['cnh', 'placa', 'telefone', 'cidade', 'uf', 'motivo_reprovacao'] as $c) {
            $this->assertTrue(Schema::hasColumn('motoristas', $c), "motoristas.{$c}");
        }
        foreach (['retirada_em', 'chave_idempotencia', 'pendente'] as $c) {
            $this->assertTrue(Schema::hasColumn('propostas_frete', $c), "propostas_frete.{$c}");
        }
        $this->assertTrue(Schema::hasColumn('comissoes_plataforma', 'cancelada_em'));

        $ordem = $this->ordem($this->fazenda(), 'o-1');
        $motorista = $this->motorista('Carlos');
        $base = ['ordem_frete_id' => $ordem, 'motorista_id' => $motorista, 'valor_proposto' => 4900] + $this->agora();
        DB::table('propostas_frete')->insert($base + ['status' => 'pendente']);

        // O banco recusa o segundo lance pendente do mesmo motorista no mesmo pedido, e aceita o que já foi retirado.
        $this->expectException(QueryException::class);
        try {
            DB::table('propostas_frete')->insert(['valor_proposto' => 5300] + $base + ['status' => 'pendente']);
        } finally {
            DB::table('propostas_frete')->insert(['valor_proposto' => 5120] + $base + ['status' => 'retirada']);
            $this->assertSame(2, DB::table('propostas_frete')->count());
        }
    }

    public function test_o_pedido_antigo_continua_inteiro_e_sem_os_campos_novos(): void
    {
        $id = $this->ordem($this->fazenda(), 'antigo');

        $linha = DB::table('ordens_frete')->find($id);

        $this->assertSame('aguardando_lance', $linha->status);
        foreach (['origem_cidade', 'destino_cidade', 'cabecas', 'data_desejada', 'embarque', 'telefone_contato', 'feito_em'] as $c) {
            $this->assertNull($linha->{$c}, $c);
        }
    }

    public function test_o_down_sobe_desce_e_sobe_com_dados_antigos(): void
    {
        $fazenda = $this->fazenda();
        $ordem = $this->ordem($fazenda, 'o-ciclo');
        $motorista = $this->motorista('Pedro');
        DB::table('propostas_frete')->insert(['ordem_frete_id' => $ordem, 'motorista_id' => $motorista, 'valor_proposto' => 4321.09, 'status' => 'pendente'] + $this->agora());

        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('ordens_frete', 'cabecas'));
        $this->assertFalse(Schema::hasColumn('motoristas', 'placa'));
        $this->assertFalse(Schema::hasColumn('propostas_frete', 'pendente'));
        $this->assertFalse(Schema::hasColumn('comissoes_plataforma', 'cancelada_em'));
        $this->assertEquals(4321.09, (float) DB::table('propostas_frete')->value('valor_proposto'));
        $this->assertSame('o-ciclo', DB::table('ordens_frete')->value('chave_idempotencia'));

        $this->migracao()->up();
        $this->assertTrue(Schema::hasColumn('ordens_frete', 'cabecas'));
        $this->assertSame(1, (int) DB::table('propostas_frete')->value('pendente'));
        $this->migracao()->down();
        $this->migracao()->up();
        $this->assertTrue(Schema::hasColumn('propostas_frete', 'chave_idempotencia'));
    }

    public function test_o_down_para_diante_de_cada_fato_novo_sem_apagar_nada(): void
    {
        $fazenda = $this->fazenda();
        $ordem = $this->ordem($fazenda, 'o-fato');
        $motorista = $this->motorista('Pedro');
        $lance = DB::table('propostas_frete')->insertGetId(['ordem_frete_id' => $ordem, 'motorista_id' => $motorista, 'valor_proposto' => 4900, 'status' => 'pendente'] + $this->agora());

        // 1. um lance retirado
        DB::table('propostas_frete')->where('id', $lance)->update(['status' => 'retirada', 'retirada_em' => now()]);
        $this->assertStringContainsString('1 lance(s) retirado(s)', $this->recusaDescer());
        DB::table('propostas_frete')->where('id', $lance)->update(['status' => 'pendente', 'retirada_em' => null]);

        // 2. um lance com a chave de reenvio
        DB::table('propostas_frete')->where('id', $lance)->update(['chave_idempotencia' => 'k-1']);
        $this->assertStringContainsString('1 lance(s) com a chave de reenvio', $this->recusaDescer());
        DB::table('propostas_frete')->where('id', $lance)->update(['chave_idempotencia' => null]);

        // 3. um pedido com os campos novos
        DB::table('ordens_frete')->where('id', $ordem)->update(['cabecas' => 38, 'embarque' => 'Curral da MS-080']);
        $this->assertStringContainsString('1 pedido(s) de frete', $this->recusaDescer());
        DB::table('ordens_frete')->where('id', $ordem)->update(['cabecas' => null, 'embarque' => null]);

        // 4. um motorista com os dados novos
        DB::table('motoristas')->where('id', $motorista)->update(['placa' => 'ABC1D23']);
        $this->assertStringContainsString('1 cadastro(s) de motorista', $this->recusaDescer());
        DB::table('motoristas')->where('id', $motorista)->update(['placa' => null]);

        // 5. uma comissão cancelada
        $comissao = DB::table('comissoes_plataforma')->insertGetId(['ordem_frete_id' => $ordem, 'valor_comissao' => 490, 'percentual_aplicado' => 10, 'cancelada_em' => now()] + $this->agora());
        $this->assertStringContainsString('1 comissão(ões) de frete cancelada(s)', $this->recusaDescer());
        DB::table('comissoes_plataforma')->where('id', $comissao)->update(['cancelada_em' => null]);

        // Nada foi apagado e as colunas seguem; limpo o estado, desce.
        $this->assertTrue(Schema::hasColumn('propostas_frete', 'retirada_em'));
        $this->assertSame(1, DB::table('propostas_frete')->count());
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('propostas_frete', 'retirada_em'));
        $this->migracao()->up();
    }
}
