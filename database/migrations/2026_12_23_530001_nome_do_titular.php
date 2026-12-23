<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 3 (TIT1, DQ13): o nome ou a razão social do titular. Nulo até a primeira verificação.
// O down() PARA, sem apagar nada, quando algum titular já tem nome.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('titulares', function (Blueprint $table) {
            $table->string('nome', 150)->nullable();
        });
    }

    public function down(): void
    {
        $comNome = DB::table('titulares')->whereNotNull('nome')->count();
        if ($comNome > 0) {
            throw new RuntimeException("Não dá para descer: {$comNome} titular(es) com o nome gravado, e descer o apagaria. Nada foi apagado.");
        }

        Schema::table('titulares', function (Blueprint $table) {
            $table->dropColumn('nome');
        });
    }
};
