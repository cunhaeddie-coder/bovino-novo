<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 4 (CA1, DQ12): quem lançou à mão e, no lançamento contrário, o lançamento que ele desfaz (único: um lançamento
// se desfaz uma vez só). O down() PARA, sem apagar nada, quando algum lançamento já gravou um deles.
//
// No SQLite (a suíte), o Laravel refaz a tabela para criar ou tirar uma chave estrangeira, e a `lancamentos` aponta para ela
// mesma. Lá a chave entra na própria coluna, e a coluna sai sem refazer a tabela.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE lancamentos ADD COLUMN usuario_id integer REFERENCES usuarios (id)');
            DB::statement('ALTER TABLE lancamentos ADD COLUMN desfaz_lancamento_id integer REFERENCES lancamentos (id)');
        } else {
            Schema::table('lancamentos', function (Blueprint $table) {
                $table->foreignId('usuario_id')->nullable()->constrained('usuarios');
                $table->foreignId('desfaz_lancamento_id')->nullable()->constrained('lancamentos');
            });
        }

        Schema::table('lancamentos', function (Blueprint $table) {
            $table->unique('desfaz_lancamento_id');
        });
    }

    public function down(): void
    {
        $gravados = DB::table('lancamentos')->where(function ($consulta) {
            $consulta->whereNotNull('usuario_id')->orWhereNotNull('desfaz_lancamento_id');
        })->count();
        if ($gravados > 0) {
            throw new RuntimeException("Não dá para descer: {$gravados} lançamento(s) com quem lançou ou o que desfaz gravados, e descer os apagaria. Nada foi apagado.");
        }

        // No MySQL, a chave estrangeira sai antes do índice que ela usa (1553), e o índice antes da coluna.
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('lancamentos', function (Blueprint $table) {
                $table->dropForeign(['usuario_id']);
                $table->dropForeign(['desfaz_lancamento_id']);
            });
        }
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropUnique(['desfaz_lancamento_id']);
        });
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropColumn(['usuario_id', 'desfaz_lancamento_id']);
        });
    }
};
