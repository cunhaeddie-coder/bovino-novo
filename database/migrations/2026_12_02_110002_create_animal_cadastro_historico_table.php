<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// DA7: trilha de quem completou o cadastro do animal (sexo, categoria, raça),
// com o antes e o depois de cada animal. Uma linha por ação; a chave de
// idempotência é escopada pela fazenda.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('animal_cadastro_historico', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->json('alteracoes');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->unique(['fazenda_id', 'chave_idempotencia'], 'animal_cadastro_historico_chave_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('animal_cadastro_historico');
    }
};
