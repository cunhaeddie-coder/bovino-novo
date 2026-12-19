<?php

namespace Tests\Feature\VerticalGta;

use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 4, pacote 5 (E4-A5.02, DE14, LSV1): a migração da separação e da GTA sobe, desce e sobe; o down() que perderia um fato PARA.
 * Molde: `VerticalNascimento/MigracaoPartoPrematuroTest`.
 */
class MigracaoSeparacaoEGtaTest extends TestCase
{
    use RefreshDatabase;

    private const ARQUIVO = '2026_12_19_200001_separacao_e_gta.php';

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/'.self::ARQUIVO;
    }

    private function fazenda(): int
    {
        return DB::table('fazendas')->insertGetId(['nome' => 'Fazenda Boa Vista', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function usuario(): int
    {
        return app(AuthService::class)->registrar('Bruno Costa', 'bruno'.uniqid().'@fazenda.com', null, 'senha123')->id;
    }

    /** Uma GTA como a de antes do pacote: sem nenhuma coluna nova. */
    private function gta(int $fazenda, string $chave, string $status = 'emitida'): int
    {
        return DB::table('gtas')->insertGetId([
            'fazenda_id' => $fazenda, 'animal_ids' => json_encode([1, 2]), 'destino' => 'Frigorífico Pantanal', 'quantidade_declarada' => 2,
            'valor_bruto' => 6600, 'status' => $status, 'data_emissao' => '2026-12-01 00:00:00', 'chave_idempotencia' => $chave,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function separacao(int $fazenda, string $chave): int
    {
        return DB::table('separacoes_venda')->insertGetId([
            'fazenda_id' => $fazenda, 'animal_ids' => json_encode([3, 4, 5]), 'valor_total' => 4125, 'status' => 'aberta',
            'data_separacao' => '2026-11-28 00:00:00', 'chave_idempotencia' => $chave, 'created_at' => now(), 'updated_at' => now(),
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

    public function test_sobe_com_as_colunas_novas_todas_nulas_e_a_chave_para_a_gta(): void
    {
        foreach (['cancelada_em', 'motivo_cancelamento'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('gtas', $coluna), "gtas.{$coluna}");
        }
        foreach (['cancelada_em', 'motivo_cancelamento', 'valor_final', 'comprador', 'gta_id'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('separacoes_venda', $coluna), "separacoes_venda.{$coluna}");
            $this->assertTrue(collect(Schema::getColumns('separacoes_venda'))->firstWhere('name', $coluna)['nullable'], "{$coluna} aceita nulo");
        }

        $fazenda = $this->fazenda();
        $gta = $this->gta($fazenda, 'gta-1');
        $separacao = $this->separacao($fazenda, 'sep-1');

        $linhaGta = DB::table('gtas')->find($gta);
        $this->assertNull($linhaGta->cancelada_em);
        $this->assertNull($linhaGta->motivo_cancelamento);
        $linha = DB::table('separacoes_venda')->find($separacao);
        foreach (['cancelada_em', 'motivo_cancelamento', 'valor_final', 'comprador', 'gta_id'] as $coluna) {
            $this->assertNull($linha->{$coluna}, $coluna);
        }

        // A separação que virou a GTA aponta para uma GTA que existe: a chave estrangeira recusa a que não existe.
        DB::table('separacoes_venda')->where('id', $separacao)->update(['gta_id' => $gta, 'status' => 'virou_gta']);
        $this->assertSame($gta, (int) DB::table('separacoes_venda')->where('id', $separacao)->value('gta_id'));
    }

    public function test_o_ciclo_desce_sobe_e_o_que_estava_gravado_continua_sem_conversao(): void
    {
        $fazenda = $this->fazenda();
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('gtas', 'cancelada_em'));
        $this->assertFalse(Schema::hasColumn('separacoes_venda', 'gta_id'));
        $this->assertFalse(Schema::hasColumn('separacoes_venda', 'comprador'));

        $gta = $this->gta($fazenda, 'gta-antiga', 'concluida');
        $separacao = $this->separacao($fazenda, 'sep-antiga');

        $this->migracao()->up();

        $this->assertTrue(Schema::hasColumn('gtas', 'motivo_cancelamento'));
        $this->assertTrue(Schema::hasColumn('separacoes_venda', 'valor_final'));
        $this->assertSame('concluida', DB::table('gtas')->where('id', $gta)->value('status'));
        $this->assertSame('6600.00', number_format((float) DB::table('gtas')->where('id', $gta)->value('valor_bruto'), 2, '.', ''));
        $this->assertNull(DB::table('gtas')->where('id', $gta)->value('cancelada_em'));
        $this->assertSame('aberta', DB::table('separacoes_venda')->where('id', $separacao)->value('status'));
        $this->assertNull(DB::table('separacoes_venda')->where('id', $separacao)->value('gta_id'));
    }

    public function test_desce_sem_nada_dos_tipos_novos_e_sobe_de_novo(): void
    {
        $fazenda = $this->fazenda();
        $this->gta($fazenda, 'gta-livre');
        $this->separacao($fazenda, 'sep-livre');

        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('gtas', 'cancelada_em'));
        $this->assertFalse(Schema::hasColumn('separacoes_venda', 'valor_final'));
        $this->assertSame(1, DB::table('gtas')->count());
        $this->assertSame(1, DB::table('separacoes_venda')->count());

        $this->migracao()->up();
        $this->migracao()->down();
        $this->migracao()->up();
        $this->assertTrue(Schema::hasColumns('separacoes_venda', ['cancelada_em', 'motivo_cancelamento', 'valor_final', 'comprador', 'gta_id']));
    }

    public function test_o_down_para_com_uma_gta_cancelada_e_desce_quando_ela_deixa_de_existir(): void
    {
        $fazenda = $this->fazenda();
        $gta = $this->gta($fazenda, 'gta-cancelada');
        DB::table('gtas')->where('id', $gta)->update(['status' => 'cancelada', 'cancelada_em' => '2026-12-08 10:00:00', 'motivo_cancelamento' => 'duplicada']);

        $frase = $this->recusaDescer();

        $this->assertStringStartsWith('Não dá para descer: ', $frase);
        $this->assertStringContainsString('Nada foi apagado.', $frase);
        $this->assertTrue(Schema::hasColumn('gtas', 'cancelada_em'), 'a coluna continua');
        $this->assertSame('duplicada', DB::table('gtas')->where('id', $gta)->value('motivo_cancelamento'));

        // O controle: sem o cancelamento, a mesma base desce.
        DB::table('gtas')->where('id', $gta)->update(['status' => 'emitida', 'cancelada_em' => null, 'motivo_cancelamento' => null]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('gtas', 'cancelada_em'));
    }

    public function test_o_down_para_com_separacao_cancelada_com_comprador_ou_que_virou_gta(): void
    {
        $fazenda = $this->fazenda();
        $gta = $this->gta($fazenda, 'gta-da-separacao');
        $cancelada = $this->separacao($fazenda, 'sep-cancelada');
        $comComprador = $this->separacao($fazenda, 'sep-comprador');
        $virou = $this->separacao($fazenda, 'sep-virou');

        DB::table('separacoes_venda')->where('id', $cancelada)->update(['status' => 'cancelada', 'cancelada_em' => '2026-12-08 10:00:00', 'motivo_cancelamento' => 'O comprador desistiu']);
        $this->assertStringContainsString('cancelamento', $this->recusaDescer());
        DB::table('separacoes_venda')->where('id', $cancelada)->update(['status' => 'aberta', 'cancelada_em' => null, 'motivo_cancelamento' => null]);

        DB::table('separacoes_venda')->where('id', $comComprador)->update(['comprador' => 'João Pereira']);
        $this->assertStringContainsString('comprador', $this->recusaDescer());
        DB::table('separacoes_venda')->where('id', $comComprador)->update(['comprador' => null]);

        DB::table('separacoes_venda')->where('id', $virou)->update(['status' => 'virou_gta', 'gta_id' => $gta]);
        $this->assertStringContainsString('virou(aram) GTA', $this->recusaDescer());
        $this->assertTrue(Schema::hasColumn('separacoes_venda', 'gta_id'));
        $this->assertSame($gta, (int) DB::table('separacoes_venda')->where('id', $virou)->value('gta_id'));

        DB::table('separacoes_venda')->where('id', $virou)->update(['status' => 'aberta', 'gta_id' => null]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('separacoes_venda', 'gta_id'));
        $this->assertSame(3, DB::table('separacoes_venda')->count());
    }

    public function test_o_down_para_com_o_valor_final_preenchido_e_desce_quando_ele_some(): void
    {
        $fazenda = $this->fazenda();
        $concluida = $this->separacao($fazenda, 'sep-valor-final');

        DB::table('separacoes_venda')->where('id', $concluida)->update(['valor_final' => 38500.50]);
        $this->assertStringContainsString('valor final', $this->recusaDescer());
        $this->assertTrue(Schema::hasColumn('separacoes_venda', 'valor_final'));
        $this->assertEqualsWithDelta(38500.50, (float) DB::table('separacoes_venda')->where('id', $concluida)->value('valor_final'), 0.001);

        // O controle: sem o valor final, a descida passa.
        DB::table('separacoes_venda')->where('id', $concluida)->update(['valor_final' => null]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('separacoes_venda', 'valor_final'));
    }

    public function test_o_down_para_com_um_desfazer_dos_tipos_novos(): void
    {
        $fazenda = $this->fazenda();
        $usuario = $this->usuario();
        $gta = $this->gta($fazenda, 'gta-desfeita');

        foreach (['gta_conclusao', 'gta_cancelamento', 'separacao_cancelamento'] as $i => $tipo) {
            DB::table('desfazeres')->insert([
                'fazenda_id' => $fazenda, 'tipo' => $tipo, 'registro_id' => $gta + $i, 'ocorrencia' => 1, 'usuario_id' => $usuario,
                'chave_idempotencia' => "k-{$tipo}", 'created_at' => now(),
            ]);
            $this->assertStringContainsString('desfazer(es) de GTA ou de separação', $this->recusaDescer(), $tipo);
            DB::table('desfazeres')->where('tipo', $tipo)->delete();
        }

        // O controle: um desfazer de OUTRO tipo não segura o down().
        DB::table('desfazeres')->insert([
            'fazenda_id' => $fazenda, 'tipo' => 'compra', 'registro_id' => 99, 'ocorrencia' => 1, 'usuario_id' => $usuario,
            'chave_idempotencia' => 'k-compra', 'created_at' => now(),
        ]);
        $this->migracao()->down();
        $this->assertFalse(Schema::hasColumn('gtas', 'cancelada_em'));
        $this->assertSame(1, DB::table('desfazeres')->count());
    }
}
