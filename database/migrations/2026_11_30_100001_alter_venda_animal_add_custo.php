<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Achado A1 / DA2 (30/11/2026): a venda passa a gravar o custo de cada animal
// (venda_animal.custo). Anulável no banco, obrigatória por guard no
// VendaService. O preenchimento das vendas existentes segue em ordem de id:
//  - venda original: animal avulso = custo_aquisicao dele; animais de lote =
//    parte de lote do CPV gravado dividida igualmente (o último absorve o
//    centavo). Exato com um lote só; com mais de um lote é a melhor estimativa,
//    porque o custo de cada lote naquele dia não foi guardado;
//  - correção: custo do mesmo animal na versão que ela corrige.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venda_animal', function (Blueprint $table) {
            $table->decimal('custo', 12, 2)->nullable()->after('animal_id');
        });

        DB::table('vendas')->orderBy('id')->chunkById(200, function ($vendas) {
            foreach ($vendas as $venda) {
                $custos = $venda->venda_original_id === null
                    ? $this->custosDeVendaOriginal($venda)
                    : $this->custosDeCorrecao($venda);

                foreach ($custos as $animalId => $custo) {
                    DB::table('venda_animal')
                        ->where('venda_id', $venda->id)
                        ->where('animal_id', $animalId)
                        ->update(['custo' => $custo]);
                }
            }
        });
    }

    public function down(): void
    {
        // Dado derivado: remover a coluna não perde nenhum fato.
        Schema::table('venda_animal', function (Blueprint $table) {
            $table->dropColumn('custo');
        });
    }

    /** @return array<int, float> */
    private function custosDeVendaOriginal(object $venda): array
    {
        $ids = DB::table('venda_animal')->where('venda_id', $venda->id)->orderBy('animal_id')->pluck('animal_id')->all();
        if ($ids === []) {
            return [];
        }

        $animais = DB::table('animais')->whereIn('id', $ids)->orderBy('id')->get(['id', 'lote_id', 'custo_aquisicao']);

        $custos = [];
        $somaAvulsos = 0.0;
        $doLote = [];
        foreach ($animais as $animal) {
            if ($animal->lote_id === null) {
                $custos[$animal->id] = round((float) $animal->custo_aquisicao, 2);
                $somaAvulsos += $custos[$animal->id];
            } else {
                $doLote[] = $animal->id;
            }
        }

        if ($doLote !== []) {
            $parteDeLote = round((float) $venda->cpv - $somaAvulsos, 2);
            $base = round($parteDeLote / count($doLote), 2);
            foreach ($doLote as $i => $animalId) {
                $custos[$animalId] = $i === count($doLote) - 1
                    ? round($parteDeLote - $base * (count($doLote) - 1), 2)
                    : $base;
            }
        }

        return $custos;
    }

    /** @return array<int, float> */
    private function custosDeCorrecao(object $venda): array
    {
        $daVersaoAnterior = DB::table('venda_animal')
            ->where('venda_id', $venda->venda_original_id)
            ->pluck('custo', 'animal_id');

        $custos = [];
        foreach (DB::table('venda_animal')->where('venda_id', $venda->id)->pluck('animal_id') as $animalId) {
            $custo = $daVersaoAnterior[$animalId] ?? null;
            if ($custo !== null) {
                $custos[$animalId] = round((float) $custo, 2);
            }
        }

        return $custos;
    }
};
