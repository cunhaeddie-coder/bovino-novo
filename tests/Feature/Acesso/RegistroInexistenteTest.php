<?php

namespace Tests\Feature\Acesso;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\IntelligenciaMercadoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * INV-029 nas ações de gravar: quem não tem relação com a fazenda recebe a mesma resposta para o registro que existe (de
 * outra fazenda) e para o id que não existe, para não confirmar que o dado de outro produtor existe. Percorre toda linha
 * de `Rotas/*.php` com registro no caminho: a pessoa de outra fazenda chama com o id que não existe e com a fazenda da dona e
 * recebe, em status e corpo, exatamente o que recebe pelo registro que existe, a recusa igual da DA12, sem efeito no banco.
 * A segunda rodada (DA23) repete a comparação com a fazenda de quem pede, onde a recusa é a do próprio registro.
 */
class RegistroInexistenteTest extends TestCase
{
    use MontaElenco, RefreshDatabase;

    private const ID_QUE_NAO_EXISTE = 987654321;

    private const MARCA = '#ID#';

    /** Linhas com registro declarado mas sem `{x}` no caminho: não há id a trocar, ficam fora da comparação (o `RegistroNoCorpoTest` as cobre). */
    private const SEM_ID_NO_CAMINHO = [
        'POST api/incendios' => 'o piquete vai no corpo: o id do corpo é do RegistroNoCorpoTest',
        'POST api/pastagem/movimentos' => 'o lote e o piquete vão no corpo: o RegistroNoCorpoTest os cobre',
        'POST api/pastagem/movimentos/previa' => 'o lote e o piquete vão no corpo: o RegistroNoCorpoTest os cobre',
    ];

    /** @var array<string,string> */
    private array $tokens = [];

    public function test_o_id_que_nao_existe_recebe_a_mesma_recusa_da_pessoa_de_outra_fazenda(): void
    {
        $grupos = [];
        $registros = [];
        foreach (TodasAsRotasTest::ARQUIVOS as $arquivo) {
            $grupo = require __DIR__."/Rotas/{$arquivo}.php";
            $registros += $grupo['registros'];
            foreach ($grupo['linhas'] as $linha) {
                $grupos[] = $linha + ['arquivo' => $arquivo];
            }
        }

        $this->elencoDoProdutor('Pessoa de Fora', 'forasteiro@inexistente.test', 'Fazenda de Fora', 'GO', '39053344705');
        [$forasteiro, $fazendaDeFora] = [$this->donoId, $this->fazendaId];
        $this->tokens['fora'] = Usuario::findOrFail($forasteiro)->createToken('elenco')->plainTextToken;
        $this->elencoDoProdutor('Gerente da Dona', 'gerente@inexistente.test', 'Fazenda do Gerente', 'SP', '11144477735');
        $gerente = $this->donoId;
        $this->tokens['gerente'] = Usuario::findOrFail($gerente)->createToken('elenco')->plainTextToken;
        $this->elencoDoProdutor('Dona do Elenco', 'dona@inexistente.test', 'Fazenda da Dona', 'MT', '52998224725');
        Papel::create(['usuario_id' => $gerente, 'fazenda_id' => $this->fazendaId, 'papel' => 'gerente']);
        Feature::for(Fazenda::findOrFail($this->fazendaId))->activate(IntelligenciaMercadoService::FEATURE);
        $this->defaultCookies = [];
        $this->defaultHeaders = [];
        $this->cookies = [];

        $c = new Cenario($this->donoId, $this->fazendaId, $forasteiro, $fazendaDeFora, $gerente, $registros);

        $conferidas = 0;
        $doCaminho = 0;
        $comAFazendaDeQuemPede = 0;
        $semIdNoCaminho = [];
        $falhas = [];
        foreach ($grupos as $linha) {
            $tipos = (array) ($linha['tipo'] ?? []);
            if ($linha['pendente'] !== null || $tipos === []) {
                continue;
            }
            $nome = $linha['metodo'].' '.$linha['caminho'];
            if (! str_contains($linha['caminho'], '{')) {
                $semIdNoCaminho[$nome] = true;

                continue;
            }
            $ids = array_map(fn (string $tipo) => $c->registro($tipo), $tipos);
            $pedido = ($linha['pedido'])($c);
            // A linha de 'caminho' (a equipe) tem o `{fazenda}` no caminho e nenhum `fazenda_id` no pedido: a marca vira a fazenda de cada rodada.
            $caminho = str_replace('{fazenda}', TodasAsRotasTest::MARCA_DA_FAZENDA, $linha['caminho']);
            $uriReal = '/'.$this->preencher($caminho, $ids);
            $uriFalsa = '/'.$this->preencher($caminho, array_fill(0, count($ids), self::ID_QUE_NAO_EXISTE));
            $doCaminho += $linha['fazenda'] === 'caminho' ? 1 : 0;
            // A guarda: nenhum par compara o pedido com ele mesmo.
            $this->assertNotSame($uriReal, $uriFalsa, "{$nome}: o par compara o pedido com ele mesmo");

            // O que a pessoa de outra fazenda recebe pelo registro que existe, com a fazenda da dona.
            $comRegistro = Efeitos::de(fn () => $this->enviar($linha, $uriReal, $pedido, $c->fazendaDaDona));
            $comRegistro->nadaNovo("{$nome}: registro de outra fazenda");
            $existe = $comRegistro->retorno;
            // E pelo id que não existe, com a fazenda da dona, e sem efeito no banco.
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uriFalsa, $pedido, $c->fazendaDaDona));
            $falta = $efeitos->retorno;
            $efeitos->nadaNovo("{$nome}: id que não existe");

            if ($existe->getStatusCode() !== $falta->getStatusCode() || $existe->json() !== $falta->json()) {
                $falhas[] = "{$nome}: registro de outra fazenda deu {$existe->getStatusCode()} ".$existe->getContent().'; id que não existe deu '.$falta->getStatusCode().' '.$falta->getContent();
            }
            $conferidas++;

            // Segunda rodada (DA23): a pessoa de fora, com a fazenda DELA, pede o registro da dona e depois o id que não existe. A frase
            // pode repetir o número pedido; trocado o número por uma marca, as duas respostas são iguais.
            $comRegistro = Efeitos::de(fn () => $this->enviar($linha, $uriReal, $pedido, $c->fazendaDoForasteiro));
            $comRegistro->nadaNovo("{$nome}: registro da dona, com a fazenda de quem pede");
            $deQuemPede = $comRegistro->retorno;
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uriFalsa, $pedido, $c->fazendaDoForasteiro));
            $efeitos->nadaNovo("{$nome}: id que não existe, com a fazenda de quem pede");
            $inexistente = $efeitos->retorno;
            if ($deQuemPede->getStatusCode() !== $inexistente->getStatusCode()
                || $this->comMarca($deQuemPede, $ids) !== $this->comMarca($inexistente, array_fill(0, count($ids), self::ID_QUE_NAO_EXISTE))) {
                $falhas[] = "{$nome}: com a fazenda de quem pede, o registro da dona deu {$deQuemPede->getStatusCode()} ".$deQuemPede->getContent().'; id que não existe deu '.$inexistente->getStatusCode().' '.$inexistente->getContent();
            }
            $comAFazendaDeQuemPede++;
        }

        $this->assertSame(array_keys(self::SEM_ID_NO_CAMINHO), array_keys($semIdNoCaminho), 'linha sem {x} no caminho que não está na lista conhecida (SEM_ID_NO_CAMINHO)');
        $this->assertSame($conferidas, $comAFazendaDeQuemPede, 'a segunda rodada não conferiu todas as linhas');
        $this->assertSame(4, $doCaminho, 'as 4 linhas da equipe com registro no caminho (reenviar, cancelar, tirar e tornar dono) têm de rodar');

        $this->assertGreaterThan(10, $conferidas, 'o laço quase não rodou');
        $this->assertSame([], $falhas, "rotas em que o id que não existe responde diferente do registro de outra fazenda:\n".implode("\n", $falhas));
    }

    /** O JSON da resposta com os números pedidos trocados por uma marca. @param list<int> $ids */
    private function comMarca(TestResponse $resposta, array $ids): string
    {
        return json_encode(self::marcar($resposta->json(), array_values(array_unique($ids))), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Troca o número pedido pela marca só dentro de texto (a frase da recusa) e nos campos de id
     * (`id`, `*_id`, `*_ids`). Um `total` ou uma quantidade que por acaso tenha o mesmo valor
     * fica como está, senão duas respostas diferentes pareceriam iguais (revisão do #107).
     *
     * @param  list<int>  $ids
     */
    private static function marcar(mixed $valor, array $ids, ?string $chave = null): mixed
    {
        if (is_string($valor)) {
            foreach ($ids as $id) {
                $valor = preg_replace('/(?<![0-9])'.$id.'(?![0-9])/', self::MARCA, $valor);
            }

            return $valor;
        }
        if (is_int($valor) && in_array($valor, $ids, true) && $chave !== null && preg_match('/(^id|_id|_ids)$/', $chave)) {
            return self::MARCA;
        }
        if (is_array($valor)) {
            $saida = [];
            foreach ($valor as $k => $v) {
                $saida[$k] = self::marcar($v, $ids, is_int($k) ? $chave : (string) $k);
            }

            return $saida;
        }

        return $valor;
    }

    /** @param list<int> $ids */
    private function preencher(string $caminho, array $ids): string
    {
        foreach ($ids as $id) {
            $caminho = preg_replace('/\{[^}]+\}/', (string) $id, $caminho, 1);
        }

        return $caminho;
    }

    /** @param array<string,mixed> $linha @param array<string,mixed> $pedido */
    private function enviar(array $linha, string $uri, array $pedido, int $fazendaId): TestResponse
    {
        $uri = str_replace(TodasAsRotasTest::MARCA_DA_FAZENDA, (string) $fazendaId, $uri);
        $dados = $linha['fazenda'] === 'caminho' ? $pedido : ['fazenda_id' => $fazendaId] + $pedido;
        app('session.store')->flush();
        app('auth')->forgetGuards();
        $this->withToken($this->tokens['fora']);
        if ($linha['fazenda'] === 'query') {
            return $this->json($linha['metodo'], $uri.'?'.http_build_query($dados));
        }

        return $this->json($linha['metodo'], $uri, $dados);
    }
}
