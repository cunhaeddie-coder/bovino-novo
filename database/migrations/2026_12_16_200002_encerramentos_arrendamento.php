<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 3 (PA10, DE14): o encerramento do contrato de arrendamento.
//  - `encerramentos_arrendamento`: o fato "o contrato terminou" (fazenda, contrato, o dia, como terminou:
//    `acordo`, `retomada` ou `outro`, a observação, quem registrou, as parcelas que ele cancelou em
//    `forma_pagamento_ids` e a chave); `UNIQUE(fazenda_id, chave_idempotencia)`; índice `(fazenda_id, arrendamento_id)`.
// O down() PARA, sem apagar nada, se houver encerramento: as parcelas que ele cancelou ficariam canceladas
// sem o fato que explica o cancelamento.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encerramentos_arrendamento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('arrendamento_id')->constrained('arrendamentos');
            $table->date('data');
            $table->string('como_terminou', 10);
            $table->string('observacao', 500)->nullable();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->json('forma_pagamento_ids');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'arrendamento_id'], 'encerramentos_arrendamento_fazenda_contrato_index');
            $table->unique(['fazenda_id', 'chave_idempotencia'], 'encerramentos_arrendamento_fazenda_chave_unique');
        });
    }

    public function down(): void
    {
        $encerramentos = DB::table('encerramentos_arrendamento')->count();
        if ($encerramentos > 0) {
            throw new RuntimeException("Não dá para descer: {$encerramentos} encerramento(s) de contrato registrado(s), e as parcelas que cancelaram ficariam canceladas sem o fato. Nada foi apagado.");
        }

        Schema::table('encerramentos_arrendamento', function (Blueprint $table) {
            $table->dropForeign(['fazenda_id']);
            $table->dropForeign(['arrendamento_id']);
            $table->dropForeign(['usuario_id']);
            $table->dropIndex('encerramentos_arrendamento_fazenda_contrato_index');
        });

        Schema::dropIfExists('encerramentos_arrendamento');
    }
};
