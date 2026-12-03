<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Acertos da etapa 2 (DAc2, migração B): o nome do animal, a marca de
// reprodução (rufião ou touro) e, com a P10 (a), a base do parto previsto na
// confirmação de prenhez. Só acrescenta: tudo anulável, os registros antigos
// ficam nulos (sem nome, sem marca, parto "contado do exame").
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('animais', function (Blueprint $table) {
            $table->string('nome', 40)->nullable()->after('raca');
            $table->string('funcao_reprodutiva', 10)->nullable()->after('sexo');
            $table->index(['fazenda_id', 'funcao_reprodutiva'], 'animais_fazenda_funcao_index');
        });

        Schema::table('confirmacoes_prenhez', function (Blueprint $table) {
            $table->string('base_parto', 20)->nullable()->after('data_parto_estimada');
            $table->date('data_base_parto')->nullable()->after('base_parto');
        });
    }

    public function down(): void
    {
        Schema::table('confirmacoes_prenhez', function (Blueprint $table) {
            $table->dropColumn(['base_parto', 'data_base_parto']);
        });

        // O índice sai antes das colunas (no SQLite, a coluna indexada não cai).
        Schema::table('animais', function (Blueprint $table) {
            $table->dropIndex('animais_fazenda_funcao_index');
        });
        Schema::table('animais', function (Blueprint $table) {
            $table->dropColumn(['nome', 'funcao_reprodutiva']);
        });
    }
};
