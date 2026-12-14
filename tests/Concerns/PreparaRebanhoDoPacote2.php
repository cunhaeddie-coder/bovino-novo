<?php

namespace Tests\Concerns;

use App\Models\Animal;
use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Piquete;
use App\Models\Usuario;
use App\Services\AuthService;
use App\Support\HojeDaFazenda;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Apoio dos testes do rebanho da etapa 4, pacote 2 (nascimento, desmama, morte ou sumiço, mudança de
 * categoria e de finalidade): uma fazenda com o dono Bruno Costa, os dias contados do "hoje da
 * fazenda" (nunca uma data escrita à mão: a CI roda a suíte em três relógios) e os atalhos de criar
 * animal, piquete e ler o que ficou gravado.
 */
trait PreparaRebanhoDoPacote2
{
    private int $fazenda;

    private int $bruno;

    private string $token;

    protected function prepararFazenda(): void
    {
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Boa Vista'])->id;
        $usuario = app(AuthService::class)->registrar('Bruno Costa', 'bruno@fazenda.com', null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        $this->bruno = $usuario->id;
        $this->token = Usuario::findOrFail($usuario->id)->createToken('teste')->plainTextToken;
    }

    /** O dia de hoje na fazenda, "AAAA-MM-DD". */
    protected function hoje(): string
    {
        return HojeDaFazenda::de($this->fazenda)->data();
    }

    /** O dia de hoje na fazenda mais $dias (negativo: antes de hoje), "AAAA-MM-DD". */
    protected function dia(int $dias): string
    {
        return Carbon::createFromFormat('!Y-m-d', $this->hoje(), 'UTC')->addDays($dias)->format('Y-m-d');
    }

    /** O dia como a tela escreve, "dd/mm/aaaa". */
    protected function br(string $dia): string
    {
        return Carbon::createFromFormat('!Y-m-d', $dia, 'UTC')->format('d/m/Y');
    }

    /** Um animal ativo da fazenda; sem nada dito, uma vaca adulta de R$ 2.400,00. */
    protected function animal(array $extra = []): Animal
    {
        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => 2400, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'adulto',
        ]);
    }

    protected function piquete(string $nome, ?int $fazenda = null): int
    {
        return Piquete::create(['fazenda_id' => $fazenda ?? $this->fazenda, 'nome' => $nome])->id;
    }

    /** @return Collection<int, EventoDominio> */
    protected function eventos(string $tipo): Collection
    {
        return EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', $tipo)->orderBy('id')->get();
    }

    /** Roda a ação e exige a recusa de regra (DomainException); com a frase, exige o texto exato. Devolve a mensagem. */
    protected function recusado(callable $acao, ?string $frase = null): string
    {
        try {
            $acao();
        } catch (\DomainException $e) {
            if ($frase !== null) {
                $this->assertSame($frase, $e->getMessage());
            }

            return $e->getMessage();
        }
        $this->fail('a ação devia ter sido recusada');
    }

    /** O dia (AAAA-MM-DD) de uma coluna de data lida do banco. */
    protected function diaDe(mixed $valor): ?string
    {
        return $valor === null ? null : substr((string) $valor, 0, 10);
    }

    /**
     * O retrato do que uma recusa não pode mexer: as contagens e os animais.
     *
     * @return array<string, mixed>
     */
    protected function retrato(): array
    {
        $retrato = [];
        foreach (['animais', 'nascimentos', 'desmamas', 'mortes', 'voltas_ao_rebanho', 'desfazeres', 'eventos_dominio', 'pesagens',
            'reclassificacoes_categoria', 'reclassificacoes_finalidade', 'vendas'] as $tabela) {
            $retrato[$tabela] = DB::getSchemaBuilder()->hasTable($tabela) ? DB::table($tabela)->count() : null;
        }
        $retrato['_animais'] = DB::table('animais')->orderBy('id')
            ->get(['id', 'status', 'categoria', 'finalidade', 'funcao_reprodutiva', 'custo_aquisicao', 'lote_id', 'piquete_id', 'data_saida'])
            ->map(fn ($a) => (array) $a)->all();

        return $retrato;
    }
}
