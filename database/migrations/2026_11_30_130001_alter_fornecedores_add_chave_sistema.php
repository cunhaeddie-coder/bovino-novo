<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// DA8b / SCHEMA-CONTRATO-FORMA-PAGAMENTO.md §11 — o animal recebido como
// pagamento de uma conta a receber entra no rebanho como uma Compra, e a
// Compra exige fornecedor. Até a decisão E1 da etapa 2 (fornecedor por
// fazenda), um único fornecedor genérico do sistema ("Animal recebido em
// pagamento") faz esse papel, achado pela chave_sistema, nunca pelo nome.
// Nullable + UNIQUE: o fornecedor comum fica com NULL (vários NULL são
// permitidos) e a chave de sistema nunca se duplica.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fornecedores', function (Blueprint $table) {
            $table->string('chave_sistema')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('fornecedores', function (Blueprint $table) {
            // Mesmo achado da migração do fazenda_id: o índice único cai primeiro.
            $table->dropUnique(['chave_sistema']);
            $table->dropColumn('chave_sistema');
        });
    }
};
