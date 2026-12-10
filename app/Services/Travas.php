<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\MovimentoPastagem;
use App\Models\Piquete;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * As travas de linha da Pastagem, num lugar só (DAp15, regra 1).
 *
 * Trava só pela chave: `animais`, `piquetes` e o movimento por `whereIn('id', …)` /
 * `where('id', …)`, em ordem de id, sem outro filtro na consulta. Fazenda, status,
 * lote e piquete se conferem em PHP, nas linhas travadas, que vêm atuais. Travar
 * por um índice que tem coluna que outra ação muda segurando a PRIMARY (`status`,
 * `piquete_id`) inverte a ordem de trava (deadlock M1 da PG16).
 *
 * A ordem de uso, em toda ação: lote, animais, movimento, piquetes e, por último, a
 * trava compartilhada da fazenda, que o `RegistraEventoDominio` pega ao gravar o evento (DA13);
 * nenhuma leitura comum antes da última trava (a foto do REPEATABLE READ nasce depois de todas).
 * Depois do primeiro `registrarEvento` da transação, nenhuma trava nova (DAp15, DA13).
 * Só este arquivo chama `lockForUpdate`: o teste TravasSoNaAjudaTest garante.
 */
class Travas
{
    /** O lote da fazenda (a consulta do `travarLote` de sempre); nulo se não é dela. */
    public function lote(int $fazendaId, int $loteId): ?Lote
    {
        return Lote::where('fazenda_id', $fazendaId)->where('id', $loteId)->lockForUpdate()->first();
    }

    /**
     * Os ids de todos os animais que apontam para o lote, em qualquer situação, travados
     * (D3 dos acertos). Só com o lote já travado: o `lote_id` só muda sob a trava do lote.
     *
     * @return array<int, int>
     */
    public function idsDoLote(int $loteId): array
    {
        return DB::table('animais')->where('lote_id', $loteId)->orderBy('id')->lockForUpdate()
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Os animais, só pela chave, em ordem de id. Linhas inteiras (com `fazenda_id`, `lote_id`,
     * `status` e `piquete_id`) para a conferência em PHP. Id que não existe simplesmente não vem.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, object>
     */
    public function animais(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : DB::table('animais')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Os piquetes, só pela chave, em ordem de id, por id. A fazenda se confere em PHP.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Piquete>
     */
    public function piquetes(array $ids): Collection
    {
        $ids = $this->ids($ids);

        return $ids === [] ? collect() : Piquete::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** O movimento, só pela chave; a fazenda se confere em PHP. */
    public function movimento(int $id): ?MovimentoPastagem
    {
        return MovimentoPastagem::where('id', $id)->lockForUpdate()->first();
    }

    /** @return array<int, int> ids únicos, inteiros, em ordem */
    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
