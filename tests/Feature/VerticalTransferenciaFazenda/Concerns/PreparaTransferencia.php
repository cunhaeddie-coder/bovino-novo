<?php

namespace Tests\Feature\VerticalTransferenciaFazenda\Concerns;

use App\Models\Animal;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Support\HojeDaFazenda;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;

/**
 * Apoio dos testes da transferência da etapa 4 (RB5, DE8, desenho 8): a Fazenda Boa Esperança (origem) e a
 * Fazenda Santa Luzia (destino) do mesmo titular, com a dona Ana nas duas, as três novilhas da compra (custos
 * diferentes entre si, R3) e as duas rotas que o pacote cria. Os dias saem do "hoje da fazenda"
 * (`HojeDaFazenda`), nunca de uma data escrita à mão: a CI roda a suíte em três relógios.
 *
 * Rotas (LC2.1, fixadas pelos testes): a E4-A2.10 só diz "transferências". Os testes usam
 * `POST /api/transferencias` (corpo: `fazenda_id` da origem, `fazenda_destino_id`, `animal_ids`, `data`,
 * `chave_idempotencia`) e `POST /api/transferencias/{id}/desfazer` (corpo: `fazenda_id` de uma das duas e
 * `chave_idempotencia`), no molde do `POST /api/compras/{compra}/desfazer`.
 */
trait PreparaTransferencia
{
    use PreparaCompraDesfazivel;

    private int $destino;

    /** O custo de cada novilha da compra padrão (diferentes entre si, R3). @var list<string> */
    private array $custosDasNovilhas = ['1810.40', '2275.15', '2490.90'];

    private function prepararAsDuasFazendas(): void
    {
        $this->prepararFazenda();
        Fazenda::where('id', $this->fazenda)->update(['nome' => 'Fazenda Boa Esperança']);
        $this->destino = $this->outraFazendaDoTitular();
    }

    /** O dia da fazenda de origem, `$diasAtras` dias antes de hoje (negativo: depois de hoje), "AAAA-MM-DD". */
    private function dia(int $diasAtras = 0, ?int $fazenda = null): string
    {
        return HojeDaFazenda::de($fazenda ?? $this->fazenda)->dia()->subDays($diasAtras)->format('Y-m-d');
    }

    private function br(string $dia): string
    {
        return substr($dia, 8, 2).'/'.substr($dia, 5, 2).'/'.substr($dia, 0, 4);
    }

    /**
     * A compra à vista de 3 novilhas na origem, 10 dias antes de hoje.
     *
     * @return array{compra: int, animais: list<int>}
     */
    private function comprarNovilhas(string $chave = 'compra-novilhas'): array
    {
        $racas = ['Nelore', 'Gir', 'Girolando'];

        return $this->comprarGarrotes($this->dia(10), $chave, array_map(fn (string $preco, string $raca) => [
            'quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => $raca, 'preco_por_cabeca' => $preco,
        ], $this->custosDasNovilhas, $racas));
    }

    /** Um animal ativo da origem, direto no banco (para o que a compra não monta). */
    private function animalNaOrigem(array $extra = [], ?int $fazenda = null): Animal
    {
        static $custo = 4100;
        $custo += 137;

        return Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'custo_aquisicao' => $custo, 'status' => 'ativo', 'sexo' => 'femea', 'categoria' => 'jovem',
            'data_entrada' => $this->dia(10),
        ]);
    }

    private function transferir(array $animais, ?int $destino = null, ?string $dia = null, string $chave = 'transferencia-1', ?int $origem = null): TestResponse
    {
        return $this->auth()->postJson('/api/transferencias', [
            'fazenda_id' => $origem ?? $this->fazenda,
            'fazenda_destino_id' => $destino ?? $this->destino,
            'animal_ids' => $animais,
            'data' => $dia ?? $this->dia(2),
            'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerTransferencia(int $transferencia, string $chave = 'desfaz-transferencia-1', array $extra = [], ?int $fazenda = null): TestResponse
    {
        return $this->auth()->postJson("/api/transferencias/{$transferencia}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'chave_idempotencia' => $chave,
        ] + $extra);
    }

    /** O animal do destino que nasceu do animal da origem. */
    private function noDestino(int $animalDaOrigem): int
    {
        return (int) DB::table('transferencia_animal')->where('animal_origem_id', $animalDaOrigem)->orderByDesc('id')->value('animal_destino_id');
    }

    private function umaSegundaPessoa(string $email, array $papeis): Usuario
    {
        $usuario = app(AuthService::class)->registrar('Carla Dias', $email, null, 'senha123');
        foreach ($papeis as $fazenda => $papel) {
            Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => $papel]);
        }

        return $usuario;
    }

    private function comoPessoa(Usuario $usuario): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$usuario->createToken('teste')->plainTextToken);
    }
}
