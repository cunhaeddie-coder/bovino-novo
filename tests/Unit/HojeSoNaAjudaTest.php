<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * DAr9 (RT02) e DAr11: o "hoje" do servidor (UTC) não serve às travas de data nem às
 * contas e vendas que nascem no servidor. Só `App\Support\HojeDaFazenda` diz que dia (e
 * que hora de parede) é agora: nenhum outro arquivo de `app/` chama `Carbon::today(`,
 * `today()`, `now()->toDateString(`, `now()->format(` (e afins) nem grava
 * `'data' => now()`; e só ele conhece o `fuso_da_fazenda`.
 *
 * DAr12 (D2): o dia de um instante gravado em UTC (`created_at`, `*_em`, `data_transferencia`)
 * também só sai de `HojeDaFazenda::diaDe()`; à noite o dia de UTC é o seguinte.
 */
class HojeSoNaAjudaTest extends TestCase
{
    private const PROIBIDOS = [
        '/(?:Carbon|CarbonImmutable)::today\(/',
        '/(?<![>:\w])today\(/',
        '/now\(\)->toDateString\(/',
        "/'data'\s*=>\s*now\(\)/",
        '/now\(\)->(?:format|toDateTimeString|toDateTimeLocalString)\(/',
    ];

    public function test_nenhum_hoje_do_servidor_fora_da_ajuda(): void
    {
        $raiz = dirname(__DIR__, 2).'/app';
        $achou = false;
        $infratores = [];

        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($arquivos as $arquivo) {
            if ($arquivo->getExtension() !== 'php' || $arquivo->getFilename() === 'HojeDaFazenda.php') {
                continue;
            }
            $achou = true;
            $codigo = $this->semComentarios((string) file_get_contents($arquivo->getPathname()));
            foreach (self::PROIBIDOS as $padrao) {
                if (preg_match($padrao, $codigo) === 1) {
                    $infratores[] = $arquivo->getFilename().' usa o hoje do servidor: '.$padrao;
                }
            }
        }
        $this->assertTrue($achou);
        $this->assertSame([], $infratores);
    }

    public function test_nenhum_dia_de_instante_fora_da_ajuda(): void
    {
        $proibidos = [
            '/(?:created_at|updated_at|(?<!pago)_em|data_transferencia|data_conclusao|data_geracao|data_indicacao)\??->(?:toDateString\(|format\(\s*\'(?:Y-m-d\'|d\/m\/Y\'))/',
            '/substr\(\(string\)\s*\$[\w>-]*(?:created_at|updated_at|(?<!pago)_em|data_transferencia|data_conclusao)\s*,\s*0\s*,\s*10\)/',
        ];
        $raiz = dirname(__DIR__, 2).'/app';
        $achou = false;
        $infratores = [];

        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($arquivos as $arquivo) {
            if ($arquivo->getExtension() !== 'php' || $arquivo->getFilename() === 'HojeDaFazenda.php') {
                continue;
            }
            $achou = true;
            $codigo = $this->semComentarios((string) file_get_contents($arquivo->getPathname()));
            foreach ($proibidos as $padrao) {
                if (preg_match($padrao, $codigo) === 1) {
                    $infratores[] = $arquivo->getFilename().' tira o dia de um instante em UTC: use HojeDaFazenda::diaDe()';
                }
            }
        }
        $this->assertTrue($achou);
        $this->assertSame([], $infratores);
    }

    public function test_o_fuso_da_fazenda_so_na_ajuda(): void
    {
        $raiz = dirname(__DIR__, 2).'/app';

        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($arquivos as $arquivo) {
            if ($arquivo->getExtension() !== 'php' || $arquivo->getFilename() === 'HojeDaFazenda.php') {
                continue;
            }
            $this->assertStringNotContainsString(
                'fuso_da_fazenda',
                $this->semComentarios((string) file_get_contents($arquivo->getPathname())),
                $arquivo->getFilename().' lê o fuso da fazenda: só HojeDaFazenda conhece'
            );
        }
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
