<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 4 (IM2, DQ10): quem paga o imposto da venda (`comprador` ou `vendedor`). Nulo nas vendas de antes, que contam
// como `vendedor`. O down() PARA, sem apagar nada, quando alguma venda já gravou quem paga.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->string('quem_paga_imposto', 10)->nullable();
        });
    }

    public function down(): void
    {
        $gravadas = DB::table('vendas')->whereNotNull('quem_paga_imposto')->count();
        if ($gravadas > 0) {
            throw new RuntimeException("Não dá para descer: {$gravadas} venda(s) com quem paga o imposto gravado, e descer o apagaria. Nada foi apagado.");
        }

        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn('quem_paga_imposto');
        });
    }
};
