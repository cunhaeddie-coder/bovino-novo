<?php

namespace Tests\Feature\Acesso;

use App\Models\Fazenda;
use App\Models\Usuario;
use App\Services\ConfiguracaoFazendaService;
use App\Services\IntelligenciaMercadoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * INV-029 nos ids de registro do corpo e da consulta (DA23, decisão 2). A dona, na fazenda dela, manda o pedido com um id de
 * registro trocado: primeiro pelo id de um registro do mesmo tipo na fazenda da pessoa de fora (o cenário espelhado) e depois por
 * 987654321, que não existe. As duas respostas têm o mesmo código e o mesmo JSON, trocado o número enviado por uma marca (a frase
 * pode repetir o número que veio no pedido, nunca um dado da outra fazenda), e nada nasce nem muda no banco. O pedido base roda por
 * último e passa: assim a recusa nunca é igual por erro de validação de outro campo.
 *
 * Os caminhos vêm de `ids_no_corpo` das linhas de `Rotas/*.php` (formato em `Rotas/Leituras.php`); o `TodasAsRotasTest` garante que
 * toda chave `*_id` do pedido está declarada. O teste conta os caminhos conferidos e falha se algum declarado não rodou.
 */
class RegistroNoCorpoTest extends TestCase
{
    use MontaElenco, RefreshDatabase;

    private const ARQUIVOS = ['Leituras', 'Dinheiro', 'Rebanho', 'Campo', 'Negocios'];

    private const ID_QUE_NAO_EXISTE = 987654321;

    private const MARCA = '#ID#';

    /** Quantos caminhos o levantamento da DA23 achou (os de registro, sem os três públicos): o teste não pode conferir menos. */
    private const PELO_MENOS = 38;

    private const NOME_DA_FAZENDA_DE_FORA = 'Fazenda de Fora';

    private string $token = '';

    public function test_o_id_de_outra_fazenda_no_corpo_recebe_a_mesma_recusa_do_id_que_nao_existe(): void
    {
        $linhas = [];
        $registros = [];
        foreach (self::ARQUIVOS as $arquivo) {
            $grupo = require __DIR__."/Rotas/{$arquivo}.php";
            $registros += $grupo['registros'];
            foreach ($grupo['linhas'] as $linha) {
                $linhas[] = $linha + ['arquivo' => $arquivo];
            }
        }

        $this->elencoDoProdutor('Pessoa de Fora', 'forasteiro@no-corpo.test', 'Fazenda de Fora', 'GO', '39053344705');
        [$forasteiro, $fazendaDeFora] = [$this->donoId, $this->fazendaId];
        $this->elencoDoProdutor('Gerente da Dona', 'gerente@no-corpo.test', 'Fazenda do Gerente', 'SP', '11144477735');
        $gerente = $this->donoId;
        $this->elencoDoProdutor('Dona do Elenco', 'dona@no-corpo.test', 'Fazenda da Dona', 'MT', '52998224725');
        $this->token = Usuario::findOrFail($this->donoId)->createToken('elenco')->plainTextToken;
        Feature::for(Fazenda::findOrFail($this->fazendaId))->activate(IntelligenciaMercadoService::FEATURE);
        $this->defaultCookies = [];
        $this->defaultHeaders = [];
        $this->cookies = [];

        // O piquete com tamanho pede a unidade de área da fazenda (no `TodasAsRotasTest` uma linha anterior a grava).
        app(ConfiguracaoFazendaService::class)->gravarPastagem($this->donoId, $this->fazendaId, ['unidade_area' => 'alqueire_paulista'], 'no-corpo-unidade');

        $dona = new Cenario($this->donoId, $this->fazendaId, $forasteiro, $fazendaDeFora, $gerente, $registros);
        $fora = $dona->espelho();

        $declarados = 0;
        $conferidos = [];
        foreach ($linhas as $linha) {
            $ids = $linha['ids_no_corpo'] ?? [];
            if ($linha['pendente'] !== null || $ids === []) {
                continue;
            }
            $declarados += count($ids);
            $nome = $linha['metodo'].' '.$linha['caminho'];
            $uri = '/'.$this->preencher($linha['caminho'], array_map(fn (string $tipo) => $dona->registro($tipo), (array) ($linha['tipo'] ?? [])));

            foreach ($ids as $caminho => $declaracao) {
                $tipo = is_array($declaracao) ? $declaracao['tipo'] : $declaracao;
                $pedido = is_array($declaracao) && isset($declaracao['pedido']) ? ($declaracao['pedido'])($dona) : ($linha['pedido'])($dona);
                $this->assertTrue(Arr::has($pedido, $caminho), "{$nome}: o pedido não leva o caminho '{$caminho}' (declare o 'pedido' que o usa)");
                $idDeFora = $fora->registro($tipo);
                $this->assertNotSame(self::ID_QUE_NAO_EXISTE, $idDeFora);
                $this->assertNotSame(Arr::get($pedido, $caminho), $idDeFora, "{$nome} {$caminho}: o id de fora é o mesmo do pedido");

                // 1) o id de um registro de outra fazenda; 2) o id que não existe. Nada nasce nem muda em nenhum dos dois.
                $deFora = Efeitos::de(fn () => $this->enviar($linha, $uri, $this->com($pedido, $caminho, $idDeFora), $dona->fazendaDaDona));
                $deFora->nadaNovo("{$nome} {$caminho}: id de outra fazenda");
                $falso = Efeitos::de(fn () => $this->enviar($linha, $uri, $this->com($pedido, $caminho, self::ID_QUE_NAO_EXISTE), $dona->fazendaDaDona));
                $falso->nadaNovo("{$nome} {$caminho}: id que não existe");

                $this->conferirIgual("{$nome} {$caminho}", $linha['metodo'], $deFora->retorno, $falso->retorno, $idDeFora);
                $conferidos["{$nome} {$caminho}"] = true;

                // O pedido que usa o campo opcional, com o registro da dona, passa (ele não é o pedido base, que roda por último).
                if (is_array($declaracao) && isset($declaracao['pedido'])) {
                    $this->assertSinalPositivo("{$nome} {$caminho}", $this->enviar($linha, $uri, $pedido, $dona->fazendaDaDona));
                }
            }

            // O sinal positivo: o pedido base, com os registros da dona, passa.
            $this->assertSinalPositivo($nome, $this->enviar($linha, $uri, ($linha['pedido'])($dona), $dona->fazendaDaDona));
        }

        $this->assertSame($declarados, count($conferidos), 'algum caminho declarado em ids_no_corpo não rodou');
        $this->assertGreaterThanOrEqual(self::PELO_MENOS, count($conferidos), 'o teste conferiu menos caminhos do que o levantamento da DA23');
    }

    /** @param array<string,mixed> $pedido */
    private function com(array $pedido, string $caminho, int $id): array
    {
        Arr::set($pedido, $caminho, $id);

        return $pedido;
    }

    /** O mesmo código e o mesmo JSON, trocado o número enviado por uma marca; sem o nome da outra fazenda. */
    private function conferirIgual(string $nome, string $metodo, TestResponse $deFora, TestResponse $falso, int $idDeFora): void
    {
        $esperado = $metodo === 'GET' ? 200 : 422;
        $this->assertSame($esperado, $deFora->getStatusCode(), "{$nome}: o id de outra fazenda deu {$deFora->getStatusCode()} ".$deFora->getContent());
        $this->assertSame($esperado, $falso->getStatusCode(), "{$nome}: o id que não existe deu {$falso->getStatusCode()} ".$falso->getContent());
        $this->assertSame(
            $this->comMarca($falso, self::ID_QUE_NAO_EXISTE),
            $this->comMarca($deFora, $idDeFora),
            "{$nome}: o id de outra fazenda recebeu uma resposta diferente do id que não existe ({$deFora->getContent()} contra {$falso->getContent()})",
        );
        $this->assertStringNotContainsString(self::NOME_DA_FAZENDA_DE_FORA, $deFora->getContent(), "{$nome}: a resposta traz o nome da outra fazenda");
        if ($metodo === 'GET') {
            foreach ((array) $deFora->json() as $chave => $valor) {
                $this->assertFalse(is_array($valor) && array_is_list($valor) && $valor !== [], "{$nome}: a consulta devolveu a lista '{$chave}' com dado de outra fazenda");
            }
        }
    }

    private function comMarca(TestResponse $resposta, int $id): string
    {
        return json_encode(self::marcar($resposta->json(), $id), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Troca o número pedido pela marca só dentro de texto (a frase da recusa) e nos campos de id
     * (`id`, `*_id`, `*_ids`). Um `total` ou uma quantidade que por acaso tenha o mesmo valor
     * fica como está, senão duas respostas diferentes pareceriam iguais (revisão do #107).
     */
    private static function marcar(mixed $valor, int $id, ?string $chave = null): mixed
    {
        if (is_string($valor)) {
            return preg_replace('/(?<![0-9])'.$id.'(?![0-9])/', self::MARCA, $valor);
        }
        if ($valor === $id && $chave !== null && preg_match('/(^id|_id|_ids)$/', $chave)) {
            return self::MARCA;
        }
        if (is_array($valor)) {
            $saida = [];
            foreach ($valor as $k => $v) {
                $saida[$k] = self::marcar($v, $id, is_int($k) ? $chave : (string) $k);
            }

            return $saida;
        }

        return $valor;
    }

    private function assertSinalPositivo(string $nome, TestResponse $resposta): void
    {
        $this->assertTrue($resposta->isSuccessful(), "{$nome}: o pedido com os registros da dona deveria passar, veio {$resposta->getStatusCode()}: ".$resposta->getContent());
    }

    /** @param list<int> $ids */
    private function preencher(string $caminho, array $ids): string
    {
        foreach ($ids as $id) {
            $caminho = preg_replace('/\{[^}]+\}/', (string) $id, $caminho, 1);
        }
        $this->assertStringNotContainsString('{', $caminho, "{$caminho}: faltou o tipo de um registro na linha");

        return $caminho;
    }

    /** @param array<string,mixed> $linha @param array<string,mixed> $pedido */
    private function enviar(array $linha, string $uri, array $pedido, int $fazendaId): TestResponse
    {
        $dados = ['fazenda_id' => $fazendaId] + $pedido;
        app('session.store')->flush();
        app('auth')->forgetGuards();
        $this->withToken($this->token);
        if ($linha['fazenda'] === 'query') {
            return $this->json($linha['metodo'], $uri.'?'.http_build_query($dados));
        }

        return $this->json($linha['metodo'], $uri, $dados);
    }
}
