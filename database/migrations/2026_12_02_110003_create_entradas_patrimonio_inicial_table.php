<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// DA8 (E5) — rebanho existente: fato próprio, sem dinheiro de verdade (nenhuma
// obrigação, compra ou fornecedor). Molde de `compras` e `compra_itens`:
// chave_idempotencia UNIQUE por (fazenda_id, chave) e pivot com o animal.
// Os valores são DECLARADOS pelo usuário. Sexo, categoria e raça declarados
// ficam no item para a trilha mostrar o que foi dito na entrada.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entradas_patrimonio_inicial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->date('data_referencia');
            $table->unsignedInteger('quantidade');
            $table->decimal('valor_total_declarado', 14, 2);
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'id']);
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });

        Schema::create('entrada_patrimonio_inicial_animais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entrada_id')->constrained('entradas_patrimonio_inicial');
            $table->foreignId('animal_id')->unique()->constrained('animais');
            $table->decimal('valor_declarado', 14, 2);
            $table->string('sexo_declarado')->nullable();
            $table->string('categoria_declarada')->nullable();
            $table->string('raca_declarada')->nullable();
        });
    }

    public function down(): void
    {
        // Filha primeiro; no MySQL a chave estrangeira cai antes do índice que a sustenta.
        Schema::table('entrada_patrimonio_inicial_animais', function (Blueprint $table) {
            $table->dropForeign(['entrada_id']);
            $table->dropForeign(['animal_id']);
        });
        Schema::dropIfExists('entrada_patrimonio_inicial_animais');

        Schema::table('entradas_patrimonio_inicial', function (Blueprint $table) {
            $table->dropForeign(['fazenda_id']);
            $table->dropForeign(['usuario_id']);
        });
        Schema::dropIfExists('entradas_patrimonio_inicial');
    }
};
