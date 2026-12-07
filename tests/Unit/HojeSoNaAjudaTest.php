<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * DAr9 (RT02): o "hoje" do servidor (UTC) não serve às travas de data nem às contas
 * que nascem no servidor. Só `App\Support\HojeDaFazenda` diz que dia é hoje: nenhum
 * outro arquivo de `app/` chama `Carbon::today(`, `today()`, `now()->toDateString(`
 * nem grava `'data' => now()`.
 */
class HojeSoNaAjudaTest extends TestCase
{
    private const PROIBIDOS = [
        '/(?:Carbon|CarbonImmutable)::today\(/',
        '/(?<![>:\w])today\(/',
        '/now\(\)->toDateString\(/',
        "/'data'\s*=>\s*now\(\)/",
    ];

    public function test_nenhum_hoje_do_servidor_fora_da_ajuda(): void
    {
        $raiz = dirname(__DIR__, 2).'/app';
        $ajuda = $raiz.'/Support/HojeDaFazenda.php';
        $achou = false;

        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($arquivos as $arquivo) {
            if ($arquivo->getExtension() !== 'php' || $arquivo->getPathname() === $ajuda) {
                continue;
            }
            $achou = true;
            $codigo = $this->semComentarios((string) file_get_contents($arquivo->getPathname()));
            foreach (self::PROIBIDOS as $padrao) {
                $this->assertSame(0, preg_match($padrao, $codigo), $arquivo->getFilename().' usa o hoje do servidor: '.$padrao);
            }
        }
        $this->assertTrue($achou);
    }

    public function test_a_ajuda_existe(): void
    {
        $ajuda = dirname(__DIR__, 2).'/app/Support/HojeDaFazenda.php';

        $this->assertFileExists($ajuda);
        $this->assertStringContainsString('fuso_da_fazenda', (string) file_get_contents($ajuda));
    }

    private function semComentarios(string $codigo): string
    {
        $limpo = '';
        foreach (token_get_all($codigo) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $limpo .= is_array($token) ? $token[1] : $token;
        }

        return $limpo;
    }
}
