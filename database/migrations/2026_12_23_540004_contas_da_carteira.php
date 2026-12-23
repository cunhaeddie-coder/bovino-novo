<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 4 (CA1, DQ12): quem criou a conta e o dia do saldo de abertura. Nulos nas contas de antes e na Conta Bovino.
// O down() PARA, sem apagar nada, quando alguma conta já gravou um deles.
//
// No SQLite (a suíte), o Laravel refaz a tabela para criar ou tirar uma chave estrangeira, e apagar a `contas` com lançamentos
// apontando para ela falha no commit. Lá a chave entra na própria coluna, e a coluna sai sem refazer a tabela.
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('ALTER TABLE contas ADD COLUMN usuario_id integer REFERENCES usuarios (id)');
        }

        Schema::table('contas', function (Blueprint $table) use ($sqlite) {
            if (! $sqlite) {
                $table->foreignId('usuario_id')->nullable()->constrained('usuarios');
            }
            $table->date('aberta_em')->nullable();
        });
    }

    public function down(): void
    {
        $gravadas = DB::table('contas')->where(function ($consulta) {
            $consulta->whereNotNull('usuario_id')->orWhereNotNull('aberta_em');
        })->count();
        if ($gravadas > 0) {
            throw new RuntimeException("Não dá para descer: {$gravadas} conta(s) com quem criou ou o dia da abertura gravados, e descer os apagaria. Nada foi apagado.");
        }

        // No MySQL, a chave estrangeira sai antes da coluna; o índice que ela criou sai junto com a coluna.
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('contas', function (Blueprint $table) {
                $table->dropForeign(['usuario_id']);
            });
        }
        Schema::table('contas', function (Blueprint $table) {
            $table->dropColumn(['usuario_id', 'aberta_em']);
        });
    }
};
