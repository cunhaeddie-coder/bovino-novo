<?php

namespace Tests\Feature\VerticalPesagem\Concerns;

use App\Models\Animal;
use App\Models\Lote;
use App\Services\LoteService;
use App\Support\HojeDaFazenda;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\VerticalDesfazer\Concerns\PreparaCompraDesfazivel;

/**
 * Apoio dos testes da pesagem em sessão (etapa 4, pacote 4, E4-A4.01): a fazenda com titular e o dono Bruno Costa logado
 * (`PreparaCompraDesfazivel`), os dias contados do "hoje da fazenda" (a CI roda a suíte em três relógios) e os atalhos dos dois
 * pedidos da LP2 e da LP3.
 *
 * O contrato que os testes fixam (a E4-A4.04 e a E4-A4.07 seguem):
 *  - `POST /api/pesagens`, corpo: `fazenda_id`, `modo` (`curral` ou `media`), `lote_id` (nulo no curral: "Animais sem lote"), `data`
 *    (AAAA-MM-DD), `chave_idempotencia` e, no curral, `pesagens: [{animal_id, peso}]`; na média, `peso_total` e `quantidade`.
 *    Resposta 201 (200 no reenvio): `{reenvio_detectado, sessao: {id, ...}}`.
 *  - `POST /api/pesagens/{sessao}/desfazer`, corpo: `fazenda_id`, `chave_idempotencia`, `motivo` (opcional). Resposta 201 (200 no
 *    reenvio): `{reenvio_detectado, desfazer: {id, tipo: 'sessao_pesagem'}}`.
 */
trait PreparaPesagem
{
    use PreparaCompraDesfazivel;

    /** O dia de hoje na fazenda, "AAAA-MM-DD". */
    private function hojeDaFazenda(): string
    {
        return HojeDaFazenda::de($this->fazenda)->data();
    }

    /** O dia `$dias` antes de hoje na fazenda (negativo: depois de hoje), "AAAA-MM-DD". */
    private function diaAtras(int $dias): string
    {
        return HojeDaFazenda::de($this->fazenda)->dia()->subDays($dias)->format('Y-m-d');
    }

    private function br(string $dia): string
    {
        return substr($dia, 8, 2).'/'.substr($dia, 5, 2).'/'.substr($dia, 0, 4);
    }

    /** Um animal ativo da fazenda, que já estava lá 60 dias atrás; sem nada dito, um garrote de custo só dele. */
    private function bovino(array $extra = []): Animal
    {
        static $custo = 2100;
        $custo += 173;

        return Animal::create($extra + [
            'fazenda_id' => $this->fazenda, 'lote_id' => null, 'custo_aquisicao' => $custo, 'status' => 'ativo',
            'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'data_entrada' => $this->diaAtras(60),
        ]);
    }

    /** @return list<int> os ids de `$quantos` animais ativos */
    private function bovinos(int $quantos, array $extra = []): array
    {
        return array_map(fn () => $this->bovino($extra)->id, range(1, $quantos));
    }

    /** Um lote da fazenda com os animais dentro, pelo serviço. */
    private function lote(string $nome, array $animais): int
    {
        return (int) app(LoteService::class)->criar($this->usuarioId, $this->fazenda, $nome, $animais, "lote-{$nome}")['lote']->id;
    }

    /** @param  array<int, float|int|string>  $pesos  o peso de cada animal, pelo id: `[animal_id => peso]` */
    private function pesar(array $pesos, ?string $dia = null, ?int $lote = null, string $chave = 'curral-1', array $extra = [], ?int $fazenda = null): TestResponse
    {
        $linhas = [];
        foreach ($pesos as $animal => $peso) {
            $linhas[] = ['animal_id' => $animal, 'peso' => $peso];
        }

        return $this->auth()->postJson('/api/pesagens', $extra + [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'modo' => 'curral',
            'lote_id' => $lote,
            'data' => $dia ?? $this->hojeDaFazenda(),
            'chave_idempotencia' => $chave,
            'pesagens' => $linhas,
        ]);
    }

    private function pesarPelaMedia(int $lote, float|int|string $total, int|string $quantidade, ?string $dia = null, string $chave = 'media-1', array $extra = []): TestResponse
    {
        return $this->auth()->postJson('/api/pesagens', $extra + [
            'fazenda_id' => $this->fazenda,
            'modo' => 'media',
            'lote_id' => $lote,
            'data' => $dia ?? $this->hojeDaFazenda(),
            'peso_total' => $total,
            'quantidade' => $quantidade,
            'chave_idempotencia' => $chave,
        ]);
    }

    private function desfazerSessao(int $sessao, string $chave = 'desfaz-sessao-1', array $extra = [], ?int $fazenda = null): TestResponse
    {
        return $this->auth()->postJson("/api/pesagens/{$sessao}/desfazer", [
            'fazenda_id' => $fazenda ?? $this->fazenda,
            'chave_idempotencia' => $chave,
        ] + $extra);
    }

    /** O desfazer do lote inteiro (some do mapa dos lotes vivos), no dia de hoje da fazenda. */
    private function desfazerOLote(int $lote, string $chave = 'desfaz-lote-1'): void
    {
        app(LoteService::class)->desfazer($this->usuarioId, $this->fazenda, $lote, $chave);
        $this->assertNotNull(Lote::findOrFail($lote)->desfeito_em);
    }

    /**
     * O que uma recusa não pode mexer: as contagens e os animais.
     *
     * @return array<string, mixed>
     */
    private function retratoDaPesagem(): array
    {
        $retrato = [];
        foreach (['sessoes_pesagem', 'pesagens', 'desfazeres', 'eventos_dominio', 'compras', 'animais'] as $tabela) {
            $retrato[$tabela] = DB::getSchemaBuilder()->hasTable($tabela) ? DB::table($tabela)->count() : null;
        }
        $retrato['_animais'] = DB::table('animais')->orderBy('id')->get(['id', 'status', 'lote_id', 'data_saida'])->map(fn ($a) => (array) $a)->all();

        return $retrato;
    }

    /** A resposta 422 com a frase exata e sem nenhum efeito no banco. */
    private function recusaSemEfeito(callable $pedido, string $frase): void
    {
        $antes = $this->retratoDaPesagem();

        /** @var TestResponse $resposta */
        $resposta = $pedido();

        $resposta->assertStatus(422);
        $resposta->assertJsonPath('mensagem', $frase);
        $this->assertSame($antes, $this->retratoDaPesagem(), 'a recusa não muda nada');
    }
}
