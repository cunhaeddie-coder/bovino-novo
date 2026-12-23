<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18, VD3): o valor de desmama por raça. Uma linha por raça na fazenda (`raca_normalizada`, sem diferença
// de maiúscula e acento). "Outras raças" continua nos campos `valor_desmama_*` das configurações. Começa vazia (INV-070).
// O down() PARA, sem apagar nada (LC2.35), quando há raça com valor gravado.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('valores_desmama_raca', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->string('raca');
            $table->string('raca_normalizada');
            $table->decimal('valor_macho', 14, 2)->nullable();
            $table->decimal('valor_femea', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['fazenda_id', 'raca_normalizada'], 'valores_desmama_raca_unica');
        });
    }

    public function down(): void
    {
        $linhas = DB::table('valores_desmama_raca')->count();
        if ($linhas > 0) {
            throw new RuntimeException("Não dá para descer: {$linhas} valor(es) de desmama por raça gravado(s), e descer os apagaria. Nada foi apagado.");
        }

        Schema::dropIfExists('valores_desmama_raca');
    }
};
