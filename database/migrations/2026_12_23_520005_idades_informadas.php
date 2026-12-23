<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18, DN1): a idade informada do animal que não nasceu na fazenda.
//  - `informacoes_de_idade`: a operação (de onde veio, o dia, quem e a chave);
//  - `informacao_idade_animais`: cada animal, o dia do nascimento estimado e o que valia antes.
// Começam vazias. O down() PARA, sem apagar nada (LC2.35), quando há idade informada.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('informacoes_de_idade', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('origem', 20);
            $table->date('dia');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'id'], 'info_idade_fazenda_index');
            $table->unique(['fazenda_id', 'chave_idempotencia'], 'info_idade_chave_unica');
        });

        Schema::create('informacao_idade_animais', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('informacao_id');
            $table->unsignedBigInteger('animal_id');
            $table->date('nascimento_estimado');
            $table->date('nascimento_antes')->nullable();

            $table->foreign('informacao_id', 'info_idade_animal_info_fk')->references('id')->on('informacoes_de_idade');
            $table->foreign('animal_id', 'info_idade_animal_animal_fk')->references('id')->on('animais');
            $table->unique(['informacao_id', 'animal_id'], 'info_idade_animal_unico');
            $table->index(['animal_id', 'informacao_id'], 'info_idade_animal_index');
        });
    }

    public function down(): void
    {
        $informacoes = DB::table('informacoes_de_idade')->count();
        if ($informacoes > 0) {
            throw new RuntimeException("Não dá para descer: {$informacoes} idade(s) informada(s), e descer as apagaria. Nada foi apagado.");
        }

        Schema::dropIfExists('informacao_idade_animais');
        Schema::dropIfExists('informacoes_de_idade');
    }
};
