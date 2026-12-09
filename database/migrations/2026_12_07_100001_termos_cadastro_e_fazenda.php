<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 3 / DA2 (07/12/2026), migração 3 — termos, pedido de exclusão e quem criou a fazenda.
// Só acrescenta: duas tabelas novas, duas colunas anuláveis em fazendas e, pela DA8c (09/12/2026), `usuarios.genero`
// (nulo = conta que ainda não escolheu). A migração ainda não rodou em banco que guarde estado, por isso a coluna vem aqui.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aceites_termos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('versao', 40);
            $table->char('hash_termos', 64);
            $table->char('hash_privacidade', 64);
            $table->timestamp('aceito_em');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->unique(['usuario_id', 'versao']);
        });

        Schema::create('pedidos_exclusao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->text('motivo')->nullable();
            $table->string('situacao', 20)->default('recebido');
            $table->timestamps();

            $table->index('usuario_id');
        });

        Schema::table('fazendas', function (Blueprint $table) {
            $table->foreignId('criada_por_id')->nullable()->constrained('usuarios');
            $table->string('chave_idempotencia', 80)->nullable();

            $table->unique(['criada_por_id', 'chave_idempotencia']);
        });

        Schema::table('usuarios', function (Blueprint $table) {
            $table->string('genero', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('genero');
        });

        Schema::dropIfExists('pedidos_exclusao');
        Schema::dropIfExists('aceites_termos');

        // No MySQL a chave estrangeira usa a UNIQUE como índice: ela sai antes.
        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropForeign(['criada_por_id']);
        });
        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropUnique(['criada_por_id', 'chave_idempotencia']);
        });
        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropColumn(['criada_por_id', 'chave_idempotencia']);
        });
    }
};
