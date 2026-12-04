<?php

namespace Tests\Feature\VerticalPastagem\Concerns;

use Illuminate\Support\Facades\DB;
use Tests\Feature\VerticalLote\Concerns\PreparaLote;

/**
 * Preparo comum dos testes do cadastro e da leitura dos piquetes (DAp5, DAp6).
 * Grava direto no banco, pelo modelo de dados da DAp3, para o teste não
 * depender do serviço que ainda não existe.
 */
trait PreparaPiquetes
{
    use PreparaLote;

    private function piquete(int $fazenda, string $nome, array $extra = []): int
    {
        return DB::table('piquetes')->insertGetId(array_merge([
            'fazenda_id' => $fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    /** Linha das configurações da fazenda (a linha só nasce na primeira gravação). */
    private function configurar(int $fazenda, array $campos): void
    {
        if (isset($campos['meses_seca'])) {
            $campos['meses_seca'] = json_encode($campos['meses_seca']);
        }
        $existe = DB::table('configuracoes_fazenda')->where('fazenda_id', $fazenda)->exists();
        if ($existe) {
            DB::table('configuracoes_fazenda')->where('fazenda_id', $fazenda)->update($campos + ['updated_at' => now()]);

            return;
        }
        DB::table('configuracoes_fazenda')->insert($campos + ['fazenda_id' => $fazenda, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function tipoDePastagem(int $fazenda, string $nome, bool $arquivado = false): int
    {
        return DB::table('tipos_pastagem')->insertGetId([
            'fazenda_id' => $fazenda, 'nome' => $nome, 'arquivado_em' => $arquivado ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lote(int $fazenda, string $nome): int
    {
        return DB::table('lotes')->insertGetId(['fazenda_id' => $fazenda, 'nome' => $nome, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Animal gravado direto; `piquete_id` é o lugar atual (DAp3). */
    private function animalEm(int $fazenda, ?int $piquete, array $extra = []): int
    {
        return DB::table('animais')->insertGetId(array_merge([
            'fazenda_id' => $fazenda, 'piquete_id' => $piquete, 'custo_aquisicao' => 1500.00, 'status' => 'ativo',
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    /** @return int[] */
    private function animaisEm(int $fazenda, ?int $piquete, int $quantidade, array $extra = []): array
    {
        return array_map(fn () => $this->animalEm($fazenda, $piquete, $extra), range(1, $quantidade));
    }

    /**
     * Um movimento (o fato da DAp3) com um destino. Os animais passam a ficar
     * no destino, a menos que o movimento seja desfeito (o lugar não muda).
     *
     * @param  int[]  $animais
     */
    private function mover(int $fazenda, int $usuario, string $data, int $destino, array $animais, ?int $origem = null, bool $desfeito = false): int
    {
        $movimento = DB::table('movimentos_pastagem')->insertGetId([
            'fazenda_id' => $fazenda, 'usuario_id' => $usuario, 'data' => $data,
            'desfeito_em' => $desfeito ? now() : null, 'desfeito_por' => $desfeito ? $usuario : null,
            'chave_idempotencia' => uniqid('mov'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $linhaDestino = DB::table('movimento_pastagem_destinos')->insertGetId([
            'movimento_id' => $movimento, 'piquete_id' => $destino, 'descanso' => 'primeira_entrada',
        ]);
        foreach ($animais as $animal) {
            DB::table('movimento_pastagem_animais')->insert([
                'movimento_id' => $movimento, 'destino_id' => $linhaDestino, 'animal_id' => $animal, 'piquete_origem_id' => $origem,
            ]);
            if (! $desfeito) {
                DB::table('animais')->where('id', $animal)->update(['piquete_id' => $destino]);
            }
        }

        return $movimento;
    }

    /** Saída da fazenda (venda, morte, GTA): o animal sai do ativo e fica a data. */
    private function sairDaFazenda(array $animais, string $data, string $status = 'vendido'): void
    {
        DB::table('animais')->whereIn('id', $animais)->update(['status' => $status, 'data_saida' => $data]);
    }

    /** A correção da venda devolve o animal a ativo (VendaService::corrigir). */
    private function devolverAoAtivo(array $animais): void
    {
        DB::table('animais')->whereIn('id', $animais)->update(['status' => 'ativo', 'data_saida' => null]);
    }

    private function situacaoDe(string $token, int $fazenda, int $piquete): array
    {
        $lista = $this->como($token)->getJson("/api/piquetes?fazenda_id={$fazenda}")->assertOk()->json('piquetes');

        return collect($lista)->firstWhere('id', $piquete)['situacao'];
    }
}
