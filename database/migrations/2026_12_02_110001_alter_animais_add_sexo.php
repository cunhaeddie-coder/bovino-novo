<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// DA5/DA7 (etapa 2, item 2): sexo do animal. NOT NULL com padrão 'a_sexar' no
// banco: os animais já gravados (e os criados sem sexo) ficam "a sexar", que é
// pendência a completar, sem inventar sexo (Regra Zero). Valores: macho, femea,
// a_sexar (guarda no modelo).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('animais', function (Blueprint $table) {
            $table->string('sexo', 10)->default('a_sexar')->after('raca');
            $table->index(['fazenda_id', 'sexo'], 'animais_fazenda_sexo_index');
        });
    }

    public function down(): void
    {
        // O índice sai antes da coluna (no SQLite, a coluna indexada não cai).
        // A FK de fazenda_id no MySQL continua servida pelo índice próprio dela.
        Schema::table('animais', function (Blueprint $table) {
            $table->dropIndex('animais_fazenda_sexo_index');
        });
        Schema::table('animais', function (Blueprint $table) {
            $table->dropColumn('sexo');
        });
    }
};
