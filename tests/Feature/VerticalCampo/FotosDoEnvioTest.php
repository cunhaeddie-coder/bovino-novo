<?php

namespace Tests\Feature\VerticalCampo;

use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\VerticalCampo\Concerns\PreparaCampo;
use Tests\TestCase;

/**
 * Pacote 7 (E4-A7.02, LVQ5): as fotos do envio. Até 3, até 2 MB, o tipo pelo conteúdo, no disco privado `campo`, sem duplicar no reenvio,
 * e a leitura só para o próprio vaqueiro e para quem opera.
 */
class FotosDoEnvioTest extends TestCase
{
    use PreparaCampo;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCampo();
        Carbon::setTestNow('2026-12-08 15:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function verFoto(int $envio, int $ordem, ?int $fazenda = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->get("/api/campo/envios/{$envio}/fotos/{$ordem}?fazenda_id=".($fazenda ?? $this->fazenda));
    }

    public function test_tres_fotos_ficam_no_disco_campo_com_o_caminho_da_lvq5_e_os_bytes_de_cada_uma(): void
    {
        $this->como('vaqueiro')->contar('com-fotos', [], [$this->foto('a.jpg', 30), $this->foto('b.png', 50), $this->foto('c.jpg', 70)])->assertStatus(201)->assertJsonCount(3, 'envio.fotos');

        $envio = DB::table('envios_campo')->sole();
        $fotos = DB::table('envio_fotos')->orderBy('ordem')->get();
        $this->assertSame([1, 2, 3], $fotos->pluck('ordem')->map(fn ($o) => (int) $o)->all());
        foreach ($fotos as $foto) {
            $this->assertSame("{$this->fazenda}/{$envio->id}/{$foto->ordem}.".($foto->tipo === 'jpeg' ? 'jpg' : $foto->tipo), $foto->caminho);
            Storage::disk('campo')->assertExists($foto->caminho);
            $this->assertSame(Storage::disk('campo')->size($foto->caminho), (int) $foto->bytes);
        }
    }

    public function test_o_disco_campo_e_privado_e_nao_serve_a_foto_de_fora_do_laravel(): void
    {
        $config = config('filesystems.disks.campo');
        $this->assertNotNull($config);
        $this->assertSame(storage_path('app/private/campo'), $config['root']);
        $this->assertFalse($config['serve'] ?? false);
        $this->assertSame('private', $config['visibility'] ?? 'private');
    }

    public function test_o_tipo_se_confere_pelo_conteudo_e_nao_pelo_nome(): void
    {
        $falsa = UploadedFile::fake()->createWithContent('cerca.jpg', 'isto nao e uma imagem, e um texto qualquer');
        $antes = $this->retratoDoCampo();

        $this->como('vaqueiro')->contar('foto-falsa', [], [$falsa])->assertStatus(422)->assertJsonPath('mensagem', 'A foto tem de ser uma imagem (JPEG, PNG ou WebP).');
        $this->assertSame($antes, $this->retratoDoCampo());
        $this->assertSame([], Storage::disk('campo')->allFiles());
    }

    public function test_o_reenvio_grava_a_foto_que_faltou_e_nao_duplica_as_que_ja_estao(): void
    {
        $this->como('vaqueiro')->contar('reenvio-de-foto', [], [$this->foto('a.jpg', 30), $this->foto('b.jpg', 50)])->assertStatus(201);
        $envio = $this->envioAberto('reenvio-de-foto');
        // Um erro entre o commit e o disco: a segunda foto não chegou ao disco nem ao banco.
        $segunda = DB::table('envio_fotos')->where('ordem', 2)->value('caminho');
        Storage::disk('campo')->delete($segunda);
        DB::table('envio_fotos')->where('ordem', 2)->delete();

        $this->como('vaqueiro')->contar('reenvio-de-foto', [], [$this->foto('a.jpg', 30), $this->foto('b.jpg', 50)])->assertStatus(200)->assertJsonPath('reenvio_detectado', true);

        $this->assertSame(2, DB::table('envio_fotos')->where('envio_id', $envio)->count());
        Storage::disk('campo')->assertExists($segunda);
        $this->assertCount(2, Storage::disk('campo')->allFiles());
    }

    public function test_a_foto_so_abre_para_o_proprio_vaqueiro_e_para_quem_opera(): void
    {
        $this->como('vaqueiro')->contar('foto-do-jose', [], [$this->foto()])->assertStatus(201);
        $envio = $this->envioAberto('foto-do-jose');

        foreach (['vaqueiro', 'dono', 'gerente'] as $quem) {
            $r = $this->como($quem)->verFoto($envio, 1)->assertOk();
            $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
            $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        }

        // Outro vaqueiro da mesma fazenda não vê a foto do José: "Foto não encontrada.".
        $pedro = app(AuthService::class)->registrar('Pedro Alves', 'pedro@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $pedro->id, 'fazenda_id' => $this->fazenda, 'papel' => 'vaqueiro']);
        $this->token = Usuario::findOrFail($pedro->id)->createToken('t')->plainTextToken;
        $this->verFoto($envio, 1)->assertStatus(422)->assertJsonPath('mensagem', 'Foto não encontrada.');

        // A foto que não existe tem a mesma frase; o forasteiro recebe a recusa uniforme.
        $this->como('dono')->verFoto($envio, 3)->assertStatus(422)->assertJsonPath('mensagem', 'Foto não encontrada.');
        $this->como('dono')->verFoto(999999, 1)->assertStatus(422)->assertJsonPath('mensagem', 'Foto não encontrada.');
        $fora = app(AuthService::class)->registrar('Fora Silva', 'fora@fazenda.com', null, 'senha123');
        $this->token = Usuario::findOrFail($fora->id)->createToken('t')->plainTextToken;
        $this->verFoto($envio, 1)->assertStatus(422)->assertJsonPath('codigo', 'fazenda_nao_encontrada');
    }
}
