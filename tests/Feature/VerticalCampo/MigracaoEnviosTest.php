<?php

namespace Tests\Feature\VerticalCampo;

use App\Models\EnvioCampo;
use App\Models\EnvioFoto;
use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Pacote 7 (E4-A7.03, DE14, LVQ4): a migração sobe, desce e sobe; o down() para, sem apagar nada, quando há envio. */
class MigracaoEnviosTest extends TestCase
{
    use RefreshDatabase;

    private function migracao(): Migration
    {
        return require __DIR__.'/../../../database/migrations/2026_12_20_100001_envios_do_campo.php';
    }

    private function usuario(): Usuario
    {
        return app(AuthService::class)->registrar('José Pereira', 'jose@fazenda.com', null, 'senha123');
    }

    private function envio(Fazenda $fazenda, Usuario $usuario, string $chave = 'k1'): EnvioCampo
    {
        return EnvioCampo::create([
            'fazenda_id' => $fazenda->id, 'usuario_id' => $usuario->id, 'tipo' => 'ocorrencia', 'chave_idempotencia' => $chave, 'dia' => '2026-12-10',
            'conteudo' => ['texto' => 'cerca caída'], 'alvo_tipo' => 'outro', 'texto' => 'cerca caída',
        ]);
    }

    public function test_as_duas_tabelas_e_as_colunas_da_lvq4_existem(): void
    {
        foreach (['fazenda_id', 'usuario_id', 'tipo', 'chave_idempotencia', 'dia', 'conteudo', 'alvo_tipo', 'alvo_id', 'terminado_em', 'situacao', 'rodada', 'resolvido_por', 'resolvido_em', 'motivo_descarte', 'texto', 'juntado_a_id', 'fato_tipo', 'fato_id'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('envios_campo', $coluna), $coluna);
        }
        foreach (['envio_id', 'ordem', 'caminho', 'bytes', 'tipo'] as $coluna) {
            $this->assertTrue(Schema::hasColumn('envio_fotos', $coluna), $coluna);
        }
        $this->assertFalse(Schema::hasColumn('envio_fotos', 'fazenda_id'));
    }

    public function test_a_chave_do_aparelho_e_unica_por_fazenda_e_a_ordem_da_foto_por_envio(): void
    {
        $usuario = $this->usuario();
        $boa = Fazenda::create(['nome' => 'Boa Vista', 'estado' => 'MT']);
        $santa = Fazenda::create(['nome' => 'Santa Rita', 'estado' => 'GO']);
        $envio = $this->envio($boa, $usuario);
        $this->envio($santa, $usuario);

        $this->assertThrows(fn () => $this->envio($boa, $usuario), QueryException::class);

        EnvioFoto::create(['envio_id' => $envio->id, 'ordem' => 1, 'caminho' => 'a/1.jpg', 'bytes' => 1200, 'tipo' => 'jpeg']);
        $this->assertThrows(fn () => EnvioFoto::create(['envio_id' => $envio->id, 'ordem' => 1, 'caminho' => 'a/1b.jpg', 'bytes' => 900, 'tipo' => 'jpeg']), QueryException::class);
        EnvioFoto::create(['envio_id' => $envio->id, 'ordem' => 2, 'caminho' => 'a/2.jpg', 'bytes' => 800, 'tipo' => 'jpeg']);
        $this->assertSame(2, $envio->fotos()->count());
    }

    public function test_sobe_desce_e_sobe_sem_envio(): void
    {
        $migracao = $this->migracao();

        $migracao->down();
        $this->assertFalse(Schema::hasTable('envios_campo'));
        $this->assertFalse(Schema::hasTable('envio_fotos'));

        $migracao->up();
        $this->assertTrue(Schema::hasTable('envios_campo'));
        $this->assertTrue(Schema::hasTable('envio_fotos'));
    }

    public function test_o_down_para_sem_apagar_nada_quando_ha_envio(): void
    {
        $envio = $this->envio(Fazenda::create(['nome' => 'Boa Vista', 'estado' => 'MT']), $this->usuario());
        $migracao = $this->migracao();

        try {
            $migracao->down();
            $this->fail('o down devia parar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 envio(s) do campo', $e->getMessage());
            $this->assertStringContainsString('Nada foi apagado', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('envios_campo'));
        $this->assertSame(1, EnvioCampo::count());
        $this->assertSame($envio->id, EnvioCampo::sole()->id);
    }
}
