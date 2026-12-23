<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * DAp15 (PG16a), regra 1: toda trava de linha da Pastagem, da negociação (DA23) e da equipe e do convite (DA14) mora na ajuda
 * `App\Services\Travas`. Nenhum outro arquivo da Pastagem, do lote ou do piquete
 * chama `lockForUpdate(`: a forma e a ordem das travas ficam num lugar só.
 */
class TravasSoNaAjudaTest extends TestCase
{
    public function test_nenhuma_trava_fora_da_ajuda(): void
    {
        $raiz = dirname(__DIR__, 2).'/app/Services';
        $arquivos = array_merge(
            glob($raiz.'/Pastagem/*.php') ?: [],
            [$raiz.'/PiqueteService.php', $raiz.'/LoteService.php', $raiz.'/NegociacaoService.php', $raiz.'/ConviteService.php', $raiz.'/EquipeService.php', $raiz.'/TitularService.php', $raiz.'/KycService.php', $raiz.'/AnuncioService.php', $raiz.'/SuspensaoDaVerificacao.php'],
        );
        $this->assertNotEmpty($arquivos);

        foreach ($arquivos as $arquivo) {
            $this->assertStringNotContainsString('lockForUpdate(', $this->semComentarios((string) file_get_contents($arquivo)), basename($arquivo).' trava fora da Travas');
        }
    }

    public function test_a_ajuda_existe_e_e_onde_as_travas_moram(): void
    {
        $ajuda = dirname(__DIR__, 2).'/app/Services/Travas.php';

        $this->assertFileExists($ajuda);
        $this->assertStringContainsString('lockForUpdate(', (string) file_get_contents($ajuda));
    }

    /** Os comentários que explicam a regra podem citar o nome; só o código conta. */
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
