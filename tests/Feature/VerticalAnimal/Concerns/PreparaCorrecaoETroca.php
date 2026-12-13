<?php

namespace Tests\Feature\VerticalAnimal\Concerns;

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
 * Apoio dos testes da correção de cadastro, da identificação e da troca (etapa 4, pacote 2, RB6 e RB7): a Fazenda Boa
 * Vista, o dono Bruno Costa, os animais ativos com custos diferentes entre si (R3) e as rotas que o pacote cria. Os dias
 * saem do "hoje da fazenda" (`HojeDaFazenda`), nunca de uma data escrita à mão: a CI roda a suíte em três relógios.
 *
 * Rotas (LC2.1, fixadas pelos testes): a E4-A2.10 só diz "correção de cadastro" e "trocas". Os testes usam
 * `POST /api/animais/{animal}/corrigir-cadastro` (corpo: `fazenda_id`, e só os campos que mudam entre `sexo`, `raca`,
 * `mae_id` e `identificacao`, mais `motivo` e `chave_idempotencia`), `POST /api/trocas`, `GET /api/trocas` e
 * `POST /api/trocas/{id}/desfazer`, no molde das rotas de compra.
 */
trait PreparaCorrecaoETroca
{
    use PreparaCompraDesfazivel;

    /** O dia da fazenda `$diasAtras` dias antes de hoje (negativo: depois de hoje), "AAAA-MM-DD". */
    private function dia(int $diasAtras = 0, ?int $fazenda = null): string
    {
        return HojeDaFazenda::de($fazenda ?? $this->fazenda)->dia()->subDays($diasAtras)->format('Y-m-d');
    }

    private function br(string $dia): string
    {
        return substr($dia, 8, 2).'/'.substr($dia, 5, 2).'/'.substr($dia, 0, 4);
    }

    /** Um animal ativo, chegado há 10 dias, com custo diferente de todos os outros. */
    private function animal(array $extra = [], ?int $fazenda = null): Animal
    {
        static $custo = 3000;
        $custo += 173;

        // A identificação entra por fora do `$fillable`: a coluna e o preenchimento em massa são do código do pacote.
        $identificacao = $extra['identificacao'] ?? null;
        unset($extra['identificacao']);

        $animal = Animal::create($extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => 'Nelore', 'data_entrada' => $this->dia(10),
        ]);
        if ($identificacao !== null) {
            DB::table('animais')->where('id', $animal->id)->update(['identificacao' => $identificacao]);
        }

        return $animal;
    }

    /** @param  array<string, mixed>  $campos  só os que mudam; `motivo` é opcional */
    private function corrigir(int $animal, array $campos, string $chave = 'corrige-1', ?int $fazenda = null): TestResponse
    {
        return $this->auth()->postJson("/api/animais/{$animal}/corrigir-cadastro", $campos + [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'chave_idempotencia' => $chave,
        ]);
    }

    /** @return list<array<string, mixed>> as linhas da aba Histórico da ficha, do mais novo ao mais antigo */
    private function historicoDe(int $animal, ?int $fazenda = null): array
    {
        return $this->auth()->getJson("/api/animais/{$animal}?fazenda_id=".($fazenda ?? $this->fazenda))->assertOk()->json('historico');
    }

    /** As linhas "cadastro" do histórico, juntas num antes e num depois (cada campo com o valor de antes e o de depois). */
    private function correcoesDe(int $animal): array
    {
        $antes = [];
        $depois = [];
        $itens = array_values(array_filter($this->historicoDe($animal), fn ($i) => $i['tipo'] === 'cadastro'));
        foreach ($itens as $item) {
            $antes += $item['antes'];
            $depois += $item['depois'];
        }

        return ['itens' => $itens, 'antes' => $antes, 'depois' => $depois];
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

    private function outraFazenda(string $nome = 'Fazenda Vizinha'): int
    {
        return Fazenda::create(['nome' => $nome])->id;
    }

    /** As contas e as vendas que a ação não pode mexer, contadas. @return array<string, int> */
    private function contas(): array
    {
        $contas = [];
        foreach (['compras', 'vendas', 'obrigacoes_financeiras', 'formas_pagamento', 'lancamentos', 'lancamentos_fiscais'] as $tabela) {
            $contas[$tabela] = DB::table($tabela)->count();
        }

        return $contas;
    }

    /** Os animais por inteiro, a trilha do cadastro e os eventos: o que a recusa não pode mexer. @return array<string, mixed> */
    private function fotografia(): array
    {
        return [
            'animais' => DB::table('animais')->orderBy('id')->get()->map(fn ($a) => (array) $a)->all(),
            'cadastro' => DB::table('animal_cadastro_historico')->count(),
            'eventos' => DB::table('eventos_dominio')->count(),
        ];
    }

    private function eventos(?int $fazenda = null): int
    {
        return DB::table('eventos_dominio')->where('fazenda_id', $fazenda ?? $this->fazenda)->count();
    }
}
