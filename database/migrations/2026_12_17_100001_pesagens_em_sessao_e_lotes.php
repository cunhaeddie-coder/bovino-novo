<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 4 (DE14, DE17, LP1, LP4, LP15, LP33): a pesagem em sessão e as operações de lote.
//  - `sessoes_pesagem`: a pesagem de um dia (fazenda, `lote_id` nulo: o rótulo, sem trava; o dia; o `modo`: `curral`,
//    `media` ou `chegada`; `peso_total` e `quantidade` como foram digitados na média, nulos nos outros modos; `compra_id`
//    nulo, só na chegada; quem pesou em `usuario_id`; `validado_por` nulo, que o pacote 7 preenche; a chave);
//    `UNIQUE(fazenda_id, chave_idempotencia)`; índice `(fazenda_id, data)`.
//  - `pesagens.sessao_pesagem_id` (FK nula, com índice) e `pesagens.media` (booleano, padrão falso: LP4). As pesagens que
//    já existem ficam sem sessão e sem a marca de média (não eram gravadas).
//  - `lote_operacoes`: dividir ou juntar (o tipo, o lote de origem, o de destino, `animal_ids`, o usuário, a chave);
//    `UNIQUE(fazenda_id, chave_idempotencia)`.
//  - `lote_historico.lote_operacao_id` (FK nula).
// O down() PARA, sem apagar nada (LP33), se houver sessão de pesagem ou operação de lote. A chave estrangeira cai antes do
// índice e da coluna (MySQL 1553).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sessoes_pesagem', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('lote_id')->nullable()->constrained('lotes');
            $table->date('data');
            $table->string('modo', 10);
            $table->decimal('peso_total', 10, 2)->nullable();
            $table->unsignedInteger('quantidade')->nullable();
            $table->foreignId('compra_id')->nullable()->constrained('compras');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->foreignId('validado_por')->nullable()->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'data'], 'sessoes_pesagem_fazenda_data_index');
            $table->unique(['fazenda_id', 'chave_idempotencia'], 'sessoes_pesagem_fazenda_chave_unique');
        });

        Schema::table('pesagens', function (Blueprint $table) {
            $table->foreignId('sessao_pesagem_id')->nullable()->constrained('sessoes_pesagem');
            $table->boolean('media')->default(false);
            $table->index('sessao_pesagem_id', 'pesagens_sessao_pesagem_index');
        });

        Schema::create('lote_operacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->string('tipo', 10);
            $table->foreignId('lote_origem_id')->constrained('lotes');
            $table->foreignId('lote_destino_id')->constrained('lotes');
            $table->json('animal_ids');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->unique(['fazenda_id', 'chave_idempotencia'], 'lote_operacoes_fazenda_chave_unique');
        });

        Schema::table('lote_historico', function (Blueprint $table) {
            $table->foreignId('lote_operacao_id')->nullable()->constrained('lote_operacoes');
        });
    }

    public function down(): void
    {
        $sessoes = DB::table('sessoes_pesagem')->count();
        if ($sessoes > 0) {
            throw new RuntimeException("Não dá para descer: {$sessoes} sessão(ões) de pesagem registrada(s), e descer apagaria o registro e a ligação das pesagens com a sessão. Nada foi apagado.");
        }

        $operacoes = DB::table('lote_operacoes')->count();
        if ($operacoes > 0) {
            throw new RuntimeException("Não dá para descer: {$operacoes} operação(ões) de lote (dividir ou juntar) registrada(s), e descer apagaria o registro. Nada foi apagado.");
        }

        Schema::table('lote_historico', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lote_operacao_id');
        });

        Schema::dropIfExists('lote_operacoes');

        Schema::table('pesagens', function (Blueprint $table) {
            $table->dropForeign(['sessao_pesagem_id']);
        });
        Schema::table('pesagens', function (Blueprint $table) {
            $table->dropIndex('pesagens_sessao_pesagem_index');
        });
        Schema::table('pesagens', function (Blueprint $table) {
            $table->dropColumn(['sessao_pesagem_id', 'media']);
        });

        Schema::dropIfExists('sessoes_pesagem');
    }
};
