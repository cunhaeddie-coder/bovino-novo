<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 2 (RB5, RB7, RB1, DE8, DE14).
//  - `trocas_animais`: a troca de animais com uma contraparte (texto, e `fornecedor_id` quando é um
//    fornecedor), o dia, o valor combinado, `saem` (JSON: os animais que saem, com o valor de cada
//    um) e `entram` (JSON: os que entram), com o usuário e a chave.
//  - `transferencias_fazenda.data` (dia): as transferências que já existem ganham o dia do instante
//    (`data_transferencia`) no horário da fazenda de ORIGEM (`fazendas.fuso`, o `diaDe()` dela).
//  - `nascimentos.mae_id` (FK nula para `animais`), `nasceu_morto` (padrão falso) e `modo` (nulo): os
//    nascimentos que já existem ficam sem mãe, vivos e sem modo (não foram gravados).
// O down() PARA, sem apagar nada, se houver animal `trocado` (status que só existe com a tabela). A
// chave estrangeira cai antes da coluna (MySQL 1553).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trocas_animais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->string('contraparte', 120);
            $table->foreignId('fornecedor_id')->nullable()->constrained('fornecedores');
            $table->date('dia');
            $table->decimal('valor_combinado', 14, 2);
            $table->json('saem');
            $table->json('entram');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'id']);
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });

        Schema::table('transferencias_fazenda', function (Blueprint $table) {
            $table->date('data')->nullable();
        });

        $linhas = DB::table('transferencias_fazenda')
            ->join('fazendas', 'fazendas.id', '=', 'transferencias_fazenda.fazenda_origem_id')
            ->get(['transferencias_fazenda.id', 'transferencias_fazenda.data_transferencia', 'fazendas.fuso']);
        foreach ($linhas as $linha) {
            $dia = Carbon::parse($linha->data_transferencia, 'UTC')->setTimezone($linha->fuso ?: 'America/Sao_Paulo')->format('Y-m-d');
            DB::table('transferencias_fazenda')->where('id', $linha->id)->update(['data' => $dia]);
        }

        Schema::table('nascimentos', function (Blueprint $table) {
            $table->foreignId('mae_id')->nullable()->constrained('animais');
            $table->boolean('nasceu_morto')->default(false);
            $table->string('modo', 20)->nullable();
        });
    }

    public function down(): void
    {
        $trocados = DB::table('animais')->where('status', 'trocado')->count();
        if ($trocados > 0) {
            throw new RuntimeException("Não dá para descer: {$trocados} animal(is) trocado(s) (status trocado), e esse estado não cabe sem a tabela trocas_animais. Nada foi apagado.");
        }

        Schema::table('nascimentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mae_id');
        });
        Schema::table('nascimentos', function (Blueprint $table) {
            $table->dropColumn(['nasceu_morto', 'modo']);
        });

        Schema::table('transferencias_fazenda', function (Blueprint $table) {
            $table->dropColumn('data');
        });

        Schema::dropIfExists('trocas_animais');
    }
};
