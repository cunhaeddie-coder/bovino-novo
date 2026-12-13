<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 1 (DE7, DE10, DE14): só acrescenta. Toda saída do animal fecha as etapas
// abertas dele como "não feitas" (`nao_feita_em`, `saida_tipo`, `saida_id`) e marca o
// protocolo (`interrompido_em`); o desfazer da saída reabre só as etapas fechadas por ela,
// por isso o índice em `(saida_tipo, saida_id)`. `vendas.anulacao` marca a versão de venda
// que anulou a venda (zero animais, R$ 0,00). O down() PARA, sem apagar nada, se houver
// venda anulada ou etapa `nao_feita_em` ou protocolo `interrompido_em` (LC30): sem a coluna,
// a etapa fechada parece aberta e se faria num animal que saiu (INV-072, FD1).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('etapas_protocolo', function (Blueprint $table) {
            $table->date('nao_feita_em')->nullable();
            $table->string('saida_tipo', 40)->nullable();
            $table->unsignedBigInteger('saida_id')->nullable();

            $table->index(['saida_tipo', 'saida_id'], 'etapas_protocolo_saida_index');
        });

        Schema::table('protocolos_reprodutivos', function (Blueprint $table) {
            $table->date('interrompido_em')->nullable();
        });

        Schema::table('vendas', function (Blueprint $table) {
            $table->boolean('anulacao')->default(false);
        });
    }

    public function down(): void
    {
        $anuladas = DB::table('vendas')->where('anulacao', true)->count();
        if ($anuladas > 0) {
            throw new RuntimeException("Não dá para descer: {$anuladas} venda(s) anulada(s), e esse estado não cabe sem a coluna anulacao. Nada foi apagado.");
        }

        $fechadas = DB::table('etapas_protocolo')->whereNotNull('nao_feita_em')->count();
        if ($fechadas > 0) {
            throw new RuntimeException("Não dá para descer: {$fechadas} etapa(s) de protocolo fechada(s) por uma saída (nao_feita_em), e sem a coluna ela pareceria aberta. Nada foi apagado.");
        }
        $interrompidos = DB::table('protocolos_reprodutivos')->whereNotNull('interrompido_em')->count();
        if ($interrompidos > 0) {
            throw new RuntimeException("Não dá para descer: {$interrompidos} protocolo(s) interrompido(s) por uma saída (interrompido_em), e esse estado não cabe sem a coluna. Nada foi apagado.");
        }

        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn('anulacao');
        });

        Schema::table('protocolos_reprodutivos', function (Blueprint $table) {
            $table->dropColumn('interrompido_em');
        });

        // O índice sai antes das colunas.
        Schema::table('etapas_protocolo', function (Blueprint $table) {
            $table->dropIndex('etapas_protocolo_saida_index');
        });
        Schema::table('etapas_protocolo', function (Blueprint $table) {
            $table->dropColumn(['nao_feita_em', 'saida_tipo', 'saida_id']);
        });
    }
};
