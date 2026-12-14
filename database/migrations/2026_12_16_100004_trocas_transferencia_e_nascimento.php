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
//  - `nascimentos.mae_id` (FK nula para `animais`), `mortos` (inteiro, padrão 0: LC2.8) e `modo` (nulo):
//    os nascimentos que já existem ficam sem mãe, sem mortos e sem modo (não foram gravados).
//  - `transferencia_animal.lote_id` (FK nula para `lotes`): o lote de antes, na origem (LC2.23).
// O down() PARA, sem apagar nada (LC2.35), se houver animal `trocado` (status que só existe com a
// tabela), troca (mesmo desfeita), nascimento com `mortos` maior que 0, com `mae_id` ou com `modo`, ou transferência com
// `transferencia_animal.lote_id` ou com `data` (o dia informado) diferente do dia do instante. A chave estrangeira cai antes da coluna (MySQL 1553).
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
            $table->unsignedSmallInteger('mortos')->default(0);
            $table->string('modo', 20)->nullable();
        });

        Schema::table('transferencia_animal', function (Blueprint $table) {
            $table->foreignId('lote_id')->nullable()->constrained('lotes');
        });
    }

    public function down(): void
    {
        $trocados = DB::table('animais')->where('status', 'trocado')->count();
        if ($trocados > 0) {
            throw new RuntimeException("Não dá para descer: {$trocados} animal(is) trocado(s) (status trocado), e esse estado não cabe sem a tabela trocas_animais. Nada foi apagado.");
        }

        $trocas = DB::table('trocas_animais')->count();
        if ($trocas > 0) {
            throw new RuntimeException("Não dá para descer: {$trocas} troca(s) registrada(s), mesmo desfeita(s), e descer apagaria o registro. Nada foi apagado.");
        }
        $comMortos = DB::table('nascimentos')->where('mortos', '>', 0)->count();
        if ($comMortos > 0) {
            throw new RuntimeException("Não dá para descer: {$comMortos} nascimento(s) com nascido morto, e descer apagaria a contagem. Nada foi apagado.");
        }
        $comMaeOuModo = DB::table('nascimentos')->where(fn ($q) => $q->whereNotNull('mae_id')->orWhereNotNull('modo'))->count();
        if ($comMaeOuModo > 0) {
            throw new RuntimeException("Não dá para descer: {$comMaeOuModo} nascimento(s) com a mãe ou o modo de registro guardado, e descer apagaria esse dado. Nada foi apagado.");
        }
        $comLote = DB::table('transferencia_animal')->whereNotNull('lote_id')->count();
        if ($comLote > 0) {
            throw new RuntimeException("Não dá para descer: {$comLote} animal(is) transferido(s) com o lote de antes guardado, e descer apagaria o lote. Nada foi apagado.");
        }

        // `data` guarda o dia informado pelo usuário: se for diferente do dia do instante (no horário da origem, como no up),
        // descer apagaria esse dia (LC2.35).
        $comDiaProprio = DB::table('transferencias_fazenda')
            ->join('fazendas', 'fazendas.id', '=', 'transferencias_fazenda.fazenda_origem_id')
            ->whereNotNull('transferencias_fazenda.data')
            ->get(['transferencias_fazenda.data', 'transferencias_fazenda.data_transferencia', 'fazendas.fuso'])
            ->filter(fn ($l) => Carbon::parse($l->data)->format('Y-m-d') !== Carbon::parse($l->data_transferencia, 'UTC')->setTimezone($l->fuso ?: 'America/Sao_Paulo')->format('Y-m-d'))
            ->count();
        if ($comDiaProprio > 0) {
            throw new RuntimeException("Não dá para descer: {$comDiaProprio} transferência(s) com o dia informado diferente do dia do registro, e descer apagaria o dia. Nada foi apagado.");
        }

        Schema::table('transferencia_animal', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lote_id');
        });

        Schema::table('nascimentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mae_id');
        });
        Schema::table('nascimentos', function (Blueprint $table) {
            $table->dropColumn(['mortos', 'modo']);
        });

        Schema::table('transferencias_fazenda', function (Blueprint $table) {
            $table->dropColumn('data');
        });

        Schema::dropIfExists('trocas_animais');
    }
};
