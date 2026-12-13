<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 2 (RB3, DE4, DE14): o sumiço e a volta.
//  - `mortes.tipo` (`morte` ou `sumico`, padrão `morte`) e `mortes.observacao` (texto, nulo): as
//    mortes que já existem ficam `morte`.
//  - `voltas_ao_rebanho`: "O animal voltou" (animal `sumido` ou `morto` que volta a `ativo`), com a
//    morte de que saiu, o dia, quem registrou e a chave; `UNIQUE(fazenda_id, chave_idempotencia)`.
// O down() PARA, sem apagar nada, se houver sumiço (`mortes.tipo = sumico`) ou animal `sumido`
// (status que só existe com a coluna: o estado não cabe sem ela) ou morte com `observacao` (descer a
// apagaria, LC2.35).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mortes', function (Blueprint $table) {
            $table->string('tipo', 10)->default('morte');
            $table->text('observacao')->nullable();
        });

        Schema::create('voltas_ao_rebanho', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('animal_id')->constrained('animais');
            $table->foreignId('morte_id')->constrained('mortes');
            $table->date('dia');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'id']);
            $table->unique(['fazenda_id', 'chave_idempotencia'], 'voltas_ao_rebanho_fazenda_chave_unique');
        });
    }

    public function down(): void
    {
        $sumicos = DB::table('mortes')->where('tipo', 'sumico')->count();
        if ($sumicos > 0) {
            throw new RuntimeException("Não dá para descer: {$sumicos} sumiço(s) registrado(s), e esse estado não cabe sem a coluna mortes.tipo. Nada foi apagado.");
        }
        $sumidos = DB::table('animais')->where('status', 'sumido')->count();
        if ($sumidos > 0) {
            throw new RuntimeException("Não dá para descer: {$sumidos} animal(is) sumido(s) (status sumido), e esse estado não cabe sem a coluna mortes.tipo. Nada foi apagado.");
        }

        $observadas = DB::table('mortes')->whereNotNull('observacao')->count();
        if ($observadas > 0) {
            throw new RuntimeException("Não dá para descer: {$observadas} morte(s) com observação, e descer a apagaria. Nada foi apagado.");
        }

        Schema::dropIfExists('voltas_ao_rebanho');

        Schema::table('mortes', function (Blueprint $table) {
            $table->dropColumn(['tipo', 'observacao']);
        });
    }
};
