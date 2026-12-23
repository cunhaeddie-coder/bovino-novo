<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 4 (IM3, DQ11): o imposto pago na compra de animais e na de insumo (nulo quando não informado) e a marca da
// parcela própria do imposto. O `deducao_fiscal` das compras fica como está.
// O down() PARA, sem apagar nada, quando há imposto gravado numa compra ou parcela marcada como imposto.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->decimal('imposto_pago', 14, 2)->nullable();
        });
        Schema::table('compras_insumo', function (Blueprint $table) {
            $table->decimal('imposto_pago', 14, 2)->nullable();
        });
        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->boolean('imposto')->default(false);
        });
    }

    public function down(): void
    {
        $compras = DB::table('compras')->whereNotNull('imposto_pago')->count();
        $insumos = DB::table('compras_insumo')->whereNotNull('imposto_pago')->count();
        $parcelas = DB::table('obrigacoes_financeiras')->where('imposto', true)->count();
        if ($compras > 0 || $insumos > 0 || $parcelas > 0) {
            throw new RuntimeException("Não dá para descer: há {$compras} compra(s) e {$insumos} compra(s) de insumo com imposto, e {$parcelas} conta(s) de imposto, e descer apagaria o registro. Nada foi apagado.");
        }

        Schema::table('compras', function (Blueprint $table) {
            $table->dropColumn('imposto_pago');
        });
        Schema::table('compras_insumo', function (Blueprint $table) {
            $table->dropColumn('imposto_pago');
        });
        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->dropColumn('imposto');
        });
    }
};
