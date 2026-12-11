<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 3 / DA2 (item 5), migração 5 — o convite para a equipe da fazenda.
//  - convites (nova): o link vai por e-mail e só o sha256 do token fica guardado; "vencido" é calculado por `expira_em`.
//  - papeis: + convite_id (o convite que deu origem ao papel).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->string('email');
            $table->string('nome');
            $table->string('papel', 10);
            $table->foreignId('convidado_por_id')->constrained('usuarios');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expira_em');
            $table->string('situacao', 12)->default('pendente');
            $table->foreignId('aceito_por_id')->nullable()->constrained('usuarios');
            $table->timestamp('aceito_em')->nullable();
            $table->foreignId('cancelado_por_id')->nullable()->constrained('usuarios');
            $table->timestamp('cancelado_em')->nullable();
            $table->timestamp('reenviado_em')->nullable();
            $table->string('chave_idempotencia')->nullable();
            $table->timestamps();

            $table->unique(['fazenda_id', 'chave_idempotencia']);
            $table->index(['fazenda_id', 'situacao']);
            $table->index('email');
        });

        Schema::table('papeis', function (Blueprint $table) {
            $table->foreignId('convite_id')->nullable()->constrained('convites');
        });
    }

    public function down(): void
    {
        Schema::table('papeis', function (Blueprint $table) {
            $table->dropForeign(['convite_id']);
        });
        Schema::table('papeis', function (Blueprint $table) {
            $table->dropColumn('convite_id');
        });

        Schema::dropIfExists('convites');
    }
};
