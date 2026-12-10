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
 */
class RegistroInexistenteTest extends TestCase
{
    use MontaElenco, RefreshDatabase;

    private const ARQUIVOS = ['Leituras', 'Dinheiro', 'Rebanho', 'Campo', 'Negocios'];

    private const ID_QUE_NAO_EXISTE = 987654321;

    /** @var array<string,string> */
    private array $tokens = [];

    public function test_o_id_que_nao_existe_recebe_a_mesma_recusa_da_pessoa_de_outra_fazenda(): void
    {
        $grupos = [];
        $registros = [];
        foreach (self::ARQUIVOS as $arquivo) {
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
        $falhas = [];
        foreach ($grupos as $linha) {
            $tipos = (array) ($linha['tipo'] ?? []);
            if ($linha['pendente'] !== null || $tipos === []) {
                continue;
            }
            $nome = $linha['metodo'].' '.$linha['caminho'];
            $ids = array_map(fn (string $tipo) => $c->registro($tipo), $tipos);
            $pedido = ($linha['pedido'])($c);
            $uriReal = '/'.$this->preencher($linha['caminho'], $ids);
            $uriFalsa = '/'.$this->preencher($linha['caminho'], array_fill(0, count($ids), self::ID_QUE_NAO_EXISTE));

            // O que a pessoa de outra fazenda recebe pelo registro que existe, com a fazenda da dona.
            $existe = $this->enviar($linha, $uriReal, $pedido, $c->fazendaDaDona);
            // E pelo id que não existe, com a fazenda da dona, e sem efeito no banco.
            $efeitos = Efeitos::de(fn () => $this->enviar($linha, $uriFalsa, $pedido, $c->fazendaDaDona));
            $falta = $efeitos->retorno;
            $efeitos->nadaNovo("{$nome}: id que não existe");

            if ($existe->getStatusCode() !== $falta->getStatusCode() || $existe->json() !== $falta->json()) {
                $falhas[] = "{$nome}: registro de outra fazenda deu {$existe->getStatusCode()} ".$existe->getContent().'; id que não existe deu '.$falta->getStatusCode().' '.$falta->getContent();
            }
            $conferidas++;
        }

        $this->assertGreaterThan(10, $conferidas, 'o laço quase não rodou');
        $this->assertSame([], $falhas, "rotas em que o id que não existe responde diferente do registro de outra fazenda:\n".implode("\n", $falhas));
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
        $dados = ['fazenda_id' => $fazendaId] + $pedido;
        app('session.store')->flush();
        app('auth')->forgetGuards();
        $this->withToken($this->tokens['fora']);
        if ($linha['fazenda'] === 'query') {
            return $this->json($linha['metodo'], $uri.'?'.http_build_query($dados));
        }

        return $this->json($linha['metodo'], $uri, $dados);
    }
}
