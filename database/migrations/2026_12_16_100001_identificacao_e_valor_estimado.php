<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 2 (RB6, RB2, DE14): só acrescenta.
//  - `animais.identificacao` (texto, nula): a marca do animal na fazenda (brinco, tatuagem).
//  - `animais.identificacao_ativa`: coluna gerada guardada, a identificação enquanto o animal está
//    `ativo`, senão nula. O `UNIQUE(fazenda_id, identificacao_ativa)` é o "não se repete entre os
//    ativos", no banco: quem saiu libera a identificação, e as nulas não colidem.
//  - `animais.custo_e_estimativa` (padrão falso): o custo do nascido na fazenda veio do valor de
//    desmama das Configurações, marcado "estimado".
//  - `configuracoes_fazenda.valor_desmama_macho` e `valor_desmama_femea` (nulos): o valor de
//    desmama, onde a `ConfiguracaoFazendaService` grava.
// Nenhuma linha antiga muda: identificação e valores ficam nulos, a estimativa falsa.
// O down() PARA, sem apagar nada (LC2.35, DE14), quando há identificação preenchida, custo estimado ou
// valor de desmama nas Configurações: descer apagaria o brinco, e o custo estimado passaria por custo
// real (INV-021). Antes de derrubar as colunas, derruba o índice (a chave estrangeira de `fazenda_id`
// segue com o índice próprio, MySQL 1553).
return new class extends Migration
{
    public function up(): void
    {
        // O SQLite (a suíte) não acrescenta coluna guardada a tabela com linhas; lá ela é virtual, com o
        // mesmo índice único. No MySQL é guardada, como a DE14 diz.
        $guardada = Schema::getConnection()->getDriverName() !== 'sqlite';
        Schema::table('animais', function (Blueprint $table) use ($guardada) {
            $table->string('identificacao', 40)->nullable();
            $gerada = $table->string('identificacao_ativa', 40)->nullable();
            $expressao = "CASE WHEN status = 'ativo' THEN identificacao ELSE NULL END";
            $guardada ? $gerada->storedAs($expressao) : $gerada->virtualAs($expressao);
            $table->boolean('custo_e_estimativa')->default(false);
        });

        Schema::table('animais', function (Blueprint $table) {
            $table->unique(['fazenda_id', 'identificacao_ativa'], 'animais_fazenda_identificacao_ativa_unique');
        });

        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            $table->decimal('valor_desmama_macho', 14, 2)->nullable();
            $table->decimal('valor_desmama_femea', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        $identificadas = DB::table('animais')->whereNotNull('identificacao')->count();
        if ($identificadas > 0) {
            throw new RuntimeException("Não dá para descer: {$identificadas} animal(is) com identificação preenchida, e descer apagaria o brinco. Nada foi apagado.");
        }
        $estimados = DB::table('animais')->where('custo_e_estimativa', true)->count();
        if ($estimados > 0) {
            throw new RuntimeException("Não dá para descer: {$estimados} animal(is) com custo estimado, e descer o faria passar por custo real. Nada foi apagado.");
        }
        $valores = DB::table('configuracoes_fazenda')->where(fn ($q) => $q->whereNotNull('valor_desmama_macho')->orWhereNotNull('valor_desmama_femea'))->count();
        if ($valores > 0) {
            throw new RuntimeException("Não dá para descer: {$valores} fazenda(s) com valor de desmama nas Configurações, e descer o apagaria. Nada foi apagado.");
        }

        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            $table->dropColumn(['valor_desmama_macho', 'valor_desmama_femea']);
        });

        Schema::table('animais', function (Blueprint $table) {
            $table->dropUnique('animais_fazenda_identificacao_ativa_unique');
        });

        Schema::table('animais', function (Blueprint $table) {
            $table->dropColumn(['identificacao_ativa', 'identificacao', 'custo_e_estimativa']);
        });
    }
};
