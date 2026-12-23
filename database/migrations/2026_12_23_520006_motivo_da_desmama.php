<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18, DI4): o motivo da desmama antes da idade. Nulo nas desmamas que já existem.
// O down() PARA, sem apagar nada (LC2.35), quando há motivo gravado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('desmamas', function (Blueprint $table) {
            $table->string('motivo', 200)->nullable();
        });
    }

    public function down(): void
    {
        $comMotivo = DB::table('desmamas')->whereNotNull('motivo')->count();
        if ($comMotivo > 0) {
            throw new RuntimeException("Não dá para descer: {$comMotivo} desmama(s) com o motivo gravado, e descer o apagaria. Nada foi apagado.");
        }

        Schema::table('desmamas', function (Blueprint $table) {
            $table->dropColumn('motivo');
        });
    }
};
