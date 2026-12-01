<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 2 / DA2 (02/12/2026) — fornecedor por fazenda.
// fazenda_id já quer dizer "este fornecedor representa a fazenda X no
// Marketplace" (ponte, UNIQUE); o dono ganha coluna própria. Anulável no
// banco: o genérico do sistema, a ponte e o geral antigo não têm dono; o
// FornecedorService sempre preenche para o fornecedor cadastrado pela fazenda.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fornecedores', function (Blueprint $table) {
            $table->foreignId('fazenda_dona_id')->nullable()->constrained('fazendas');
            $table->string('telefone', 30)->nullable();
            $table->string('documento', 14)->nullable();
            $table->timestamp('arquivado_em')->nullable();
            $table->string('chave_idempotencia')->nullable();

            $table->unique(['fazenda_dona_id', 'chave_idempotencia']);
            $table->index(['fazenda_dona_id', 'arquivado_em']);
        });
    }

    public function down(): void
    {
        // No MySQL os índices sustentam a chave estrangeira: ela sai primeiro,
        // senão dropUnique/dropIndex falham com 1553 (lição da 1d; a suíte em
        // SQLite não pega, a prova em MySQL é do spike).
        Schema::table('fornecedores', function (Blueprint $table) {
            $table->dropForeign(['fazenda_dona_id']);
            $table->dropUnique(['fazenda_dona_id', 'chave_idempotencia']);
            $table->dropIndex(['fazenda_dona_id', 'arquivado_em']);
            $table->dropColumn(['fazenda_dona_id', 'telefone', 'documento', 'arquivado_em', 'chave_idempotencia']);
        });
    }
};
