<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// E4 (DA11), passo 2 de 3: tira lotes.qtd_animais e lotes.custo_aquisicao. O código
// do passo 1 (PR 4) já não as lê nem grava; quantidade, soma e média saem dos
// animais ativos.
return new class extends Migration
{
    public function up(): void
    {
        // Cada coluna confere antes de sair: no MySQL a estrutura não volta com a
        // transação, e um 2º up() depois de uma falha não pode dar "Can't DROP".
        foreach (['qtd_animais', 'custo_aquisicao'] as $coluna) {
            if (Schema::hasColumn('lotes', $coluna)) {
                Schema::table('lotes', function (Blueprint $table) use ($coluna) {
                    $table->dropColumn($coluna);
                });
            }
        }
    }

    public function down(): void
    {
        // Devolve as duas, anuláveis (o código do passo 1 cria lote sem elas), e as
        // preenche como o down() do passo 1: animais ativos do lote. Não mexe em
        // custo de animal nenhum.
        Schema::table('lotes', function (Blueprint $table) {
            if (! Schema::hasColumn('lotes', 'qtd_animais')) {
                $table->unsignedInteger('qtd_animais')->nullable();
            }
            if (! Schema::hasColumn('lotes', 'custo_aquisicao')) {
                $table->decimal('custo_aquisicao', 14, 2)->nullable();
            }
        });

        DB::table('lotes')->orderBy('id')->each(function ($lote) {
            $ativos = DB::table('animais')->where('lote_id', $lote->id)->where('status', 'ativo');
            DB::table('lotes')->where('id', $lote->id)->update([
                'qtd_animais' => (clone $ativos)->count(),
                'custo_aquisicao' => round((float) (clone $ativos)->sum('custo_aquisicao'), 2),
            ]);
        });
    }
};
