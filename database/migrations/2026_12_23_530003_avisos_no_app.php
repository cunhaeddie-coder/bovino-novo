<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 3 (AVI1): o sino. A notificação ganha a fazenda, o link da tela, a chave que impede o aviso repetido e o
// índice da lista de cada pessoa. O aviso sem sugestão e sem conversa vale quando tem a `chave_do_aviso` (o modelo confere).
// O down() PARA, sem apagar nada, se houver aviso sem sugestão e sem conversa: o código antigo não o aceita.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->foreignId('fazenda_id')->nullable()->constrained('fazendas');
            $table->string('link', 200)->nullable();
            $table->string('chave_do_aviso', 120)->nullable()->unique();
            $table->index(['usuario_id', 'lida_em']);
        });
    }

    public function down(): void
    {
        $semOrigem = DB::table('notificacoes')->whereNull('sugestao_id')->whereNull('conversa_suporte_id')->count();
        if ($semOrigem > 0) {
            throw new RuntimeException("Não dá para descer: há {$semOrigem} aviso(s) sem sugestão e sem conversa, e descer apagaria o registro. Nada foi apagado.");
        }

        // No MySQL, o índice composto toma o lugar do índice da chave estrangeira do `usuario_id`: sem devolver um índice
        // comum antes, o drop dá 1553.
        Schema::table('notificacoes', function (Blueprint $table) {
            if (! Schema::hasIndex('notificacoes', 'notificacoes_usuario_id_index')) {
                $table->index('usuario_id', 'notificacoes_usuario_id_index');
            }
        });
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropIndex(['usuario_id', 'lida_em']);
            $table->dropUnique(['chave_do_aviso']);
            $table->dropForeign(['fazenda_id']);
        });
        Schema::table('notificacoes', function (Blueprint $table) {
            $table->dropColumn(['fazenda_id', 'link', 'chave_do_aviso']);
        });
    }
};
