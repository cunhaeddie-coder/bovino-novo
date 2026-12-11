<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DA23 revista (T52d): o propor e as ações do item 5 gravam em `DB::transaction(fn, 3)`. Com a trava de fazenda e o gap do
 * fim do anúncio, o MySQL pode desfazer uma delas com o 1213; o Laravel repete a transação inteira, e repetir é seguro porque
 * tudo o que fica fora do banco (e-mail, limites, hash, token) sai antes ou depois da closure. Esta conferência lê o código:
 * a ação que chamar `DB::transaction` sem o 3 falha.
 */
class TransacaoComRepeticaoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function acoes(): array
    {
        $dados = [
            'ConviteService' => ['convidar', 'reenviar', 'cancelar', 'aceitar', 'aceitarCriandoConta'],
            'EquipeService' => ['tirar', 'tornarDono', 'sair'],
            'FazendaService' => ['editar', 'apagar'],
            'NegociacaoService' => ['propor'],
        ];
        $linhas = [];
        foreach ($dados as $classe => $metodos) {
            foreach ($metodos as $metodo) {
                $linhas["$classe::$metodo"] = [$classe, $metodo];
            }
        }

        return $linhas;
    }

    #[DataProvider('acoes')]
    public function test_a_acao_grava_numa_transacao_com_3_tentativas(string $classe, string $metodo): void
    {
        $corpo = $this->corpoDoMetodo(dirname(__DIR__, 2)."/app/Services/{$classe}.php", $metodo);

        $this->assertSame(1, preg_match_all('/^( *).*DB::transaction\(/m', $corpo, $aberturas, PREG_SET_ORDER), "{$classe}::{$metodo} deve ter uma DB::transaction");
        $recuo = $aberturas[0][1];
        $this->assertStringContainsString("\n{$recuo}}, 3);", $corpo, "{$classe}::{$metodo}: DB::transaction sem o 3 tentativas (DA23)");
    }

    private function corpoDoMetodo(string $arquivo, string $metodo): string
    {
        $codigo = str_replace("\r\n", "\n", (string) file_get_contents($arquivo));
        $this->assertSame(1, preg_match('/\n    public function '.$metodo.'\(.*?\n    }\n/s', $codigo, $achado), "método {$metodo} não achado em ".basename($arquivo));

        return $achado[0];
    }
}
