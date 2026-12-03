<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 2, item 5 (acertos do teste do produtor, DAc2, migração A): só
// acrescenta. A unidade do insumo é anulável no banco (insumo antigo fica
// "sem unidade") e obrigatória por guarda no modelo (Princípio 4b). A compra
// de insumo desfeita é um fato novo (a compra original não muda, INV-026) e
// ganha a própria obrigação financeira a receber.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insumos', function (Blueprint $table) {
            $table->string('unidade', 10)->nullable();
        });

        Schema::create('compras_insumo_desfeitas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('compra_insumo_id')->constrained('compras_insumo');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->unique('compra_insumo_id');
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });

        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->foreignId('compra_insumo_desfeita_id')->nullable()->constrained('compras_insumo_desfeitas');
        });
    }

    public function down(): void
    {
        // A chave estrangeira sai antes da coluna (MySQL 1553).
        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->dropConstrainedForeignId('compra_insumo_desfeita_id');
        });

        Schema::dropIfExists('compras_insumo_desfeitas');

        Schema::table('insumos', function (Blueprint $table) {
            $table->dropColumn('unidade');
        });
    }
};
