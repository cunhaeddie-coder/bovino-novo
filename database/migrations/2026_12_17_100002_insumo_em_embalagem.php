<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 4 (DE14, DE17, LP20, LP22, LP26, LP29, LP33): o insumo em embalagem, a conversão de unidade e o uso com finalidade.
//  - `insumos`: `embalagem` e `embalagem_plural` (até 30, nulos), `quantidade_por_embalagem` e `preco_embalagem_referencia`
//    (decimal 14,2, nulos). Os insumos que já existem ficam sem embalagem.
//  - `compra_insumo_itens`: `quantidade_embalagens` (inteiro sem sinal, nulo) e `preco_embalagem` (decimal 14,2, nulo).
//  - `conversoes_insumo`: o fato "o insumo mudou de unidade" (fazenda, insumo, a unidade de antes e a de depois, quanto vem
//    na embalagem, a quantidade de antes e a de depois, o `valor_referencia` de antes, e o último item de compra, o último
//    consumo e a última compra desfeita no momento da conversão, que separam o movimento "de antes" do "de depois" (LP26);
//    o usuário e a chave); `UNIQUE(fazenda_id, chave_idempotencia)`; índice `insumo_id`.
//  - `consumos_insumo.finalidade` (até 120, nula). Sem `consumos_insumo.unidade` (LP29).
// O down() PARA, sem apagar nada (LP33), se houver conversão, insumo com embalagem, item comprado em embalagens ou uso com
// finalidade. A chave estrangeira cai antes da tabela e das colunas (MySQL 1553).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insumos', function (Blueprint $table) {
            $table->string('embalagem', 30)->nullable();
            $table->string('embalagem_plural', 30)->nullable();
            $table->decimal('quantidade_por_embalagem', 14, 2)->nullable();
            $table->decimal('preco_embalagem_referencia', 14, 2)->nullable();
        });

        Schema::table('compra_insumo_itens', function (Blueprint $table) {
            $table->unsignedInteger('quantidade_embalagens')->nullable();
            $table->decimal('preco_embalagem', 14, 2)->nullable();
        });

        Schema::create('conversoes_insumo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('insumo_id')->constrained('insumos');
            $table->string('unidade_antes', 10);
            $table->string('unidade_depois', 10);
            $table->decimal('quantidade_por_embalagem', 14, 2);
            $table->decimal('quantidade_antes', 14, 2);
            $table->decimal('quantidade_depois', 14, 2);
            $table->decimal('valor_referencia_antes', 14, 2);
            $table->foreignId('ultimo_item_compra_id')->nullable()->constrained('compra_insumo_itens');
            $table->foreignId('ultimo_consumo_id')->nullable()->constrained('consumos_insumo');
            $table->foreignId('ultima_compra_desfeita_id')->nullable()->constrained('compras_insumo_desfeitas');
            $table->foreignId('ultimo_desfazer_id')->nullable()->constrained('desfazeres');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index('insumo_id', 'conversoes_insumo_insumo_index');
            $table->unique(['fazenda_id', 'chave_idempotencia'], 'conversoes_insumo_fazenda_chave_unique');
        });

        Schema::table('consumos_insumo', function (Blueprint $table) {
            $table->string('finalidade', 120)->nullable();
        });
    }

    public function down(): void
    {
        $conversoes = DB::table('conversoes_insumo')->count();
        if ($conversoes > 0) {
            throw new RuntimeException("Não dá para descer: {$conversoes} conversão(ões) de unidade registrada(s), e o estoque já está na unidade nova. Nada foi apagado.");
        }

        $comEmbalagem = DB::table('insumos')->where(fn ($q) => $q->whereNotNull('embalagem')
            ->orWhereNotNull('embalagem_plural')
            ->orWhereNotNull('quantidade_por_embalagem')
            ->orWhereNotNull('preco_embalagem_referencia'))->count();
        if ($comEmbalagem > 0) {
            throw new RuntimeException("Não dá para descer: {$comEmbalagem} insumo(s) com embalagem cadastrada, e descer apagaria o cadastro. Nada foi apagado.");
        }

        $itensEmEmbalagem = DB::table('compra_insumo_itens')->where(fn ($q) => $q->whereNotNull('quantidade_embalagens')->orWhereNotNull('preco_embalagem'))->count();
        if ($itensEmEmbalagem > 0) {
            throw new RuntimeException("Não dá para descer: {$itensEmEmbalagem} item(ns) de compra em embalagens, e descer apagaria a quantidade de embalagens e o preço delas. Nada foi apagado.");
        }

        $comFinalidade = DB::table('consumos_insumo')->whereNotNull('finalidade')->count();
        if ($comFinalidade > 0) {
            throw new RuntimeException("Não dá para descer: {$comFinalidade} uso(s) de insumo com finalidade, e descer apagaria o motivo. Nada foi apagado.");
        }

        Schema::table('consumos_insumo', function (Blueprint $table) {
            $table->dropColumn('finalidade');
        });

        Schema::table('conversoes_insumo', function (Blueprint $table) {
            $table->dropForeign(['fazenda_id']);
            $table->dropForeign(['insumo_id']);
            $table->dropForeign(['ultimo_item_compra_id']);
            $table->dropForeign(['ultimo_consumo_id']);
            $table->dropForeign(['ultima_compra_desfeita_id']);
            $table->dropForeign(['ultimo_desfazer_id']);
            $table->dropForeign(['usuario_id']);
            $table->dropIndex('conversoes_insumo_insumo_index');
        });
        Schema::dropIfExists('conversoes_insumo');

        Schema::table('compra_insumo_itens', function (Blueprint $table) {
            $table->dropColumn(['quantidade_embalagens', 'preco_embalagem']);
        });

        Schema::table('insumos', function (Blueprint $table) {
            $table->dropColumn(['embalagem', 'embalagem_plural', 'quantidade_por_embalagem', 'preco_embalagem_referencia']);
        });
    }
};
