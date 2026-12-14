<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 2 (RB2, RB4, DE8, DE14).
//  - `desmamas`: o fato da desmama (os animais, o dia e, em `valores`, o JSON de cada animal com a
//    categoria e o custo de antes e o novo, para o desfazer), com o usuário e a chave.
//  - `data` (dia) e `antes` (JSON: o que valia antes) em `reclassificacoes_categoria` e
//    `reclassificacoes_finalidade`. As mudanças que já existem ganham `data` pelo dia do
//    `created_at` no horário da fazenda (`fazendas.fuso`, o mesmo `diaDe()` do registro); o
//    `antes` delas fica nulo (o valor de antes não foi gravado).
// O down() PARA, sem apagar nada (LC2.35), quando há desmama ou mudança com `antes` preenchido: descer
// apagaria o registro de que o desfazer precisa, e o efeito ficaria.
return new class extends Migration
{
    private const TABELAS = ['reclassificacoes_categoria', 'reclassificacoes_finalidade'];

    public function up(): void
    {
        Schema::create('desmamas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->date('dia');
            $table->json('animal_ids');
            $table->json('valores');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('chave_idempotencia');
            $table->timestamps();

            $table->index(['fazenda_id', 'id']);
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });

        foreach (self::TABELAS as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->date('data')->nullable();
                $table->json('antes')->nullable();
            });

            $linhas = DB::table($tabela)
                ->join('fazendas', 'fazendas.id', '=', "{$tabela}.fazenda_id")
                ->get(["{$tabela}.id", "{$tabela}.created_at", 'fazendas.fuso']);
            foreach ($linhas as $linha) {
                $dia = Carbon::parse($linha->created_at, 'UTC')->setTimezone($linha->fuso ?: 'America/Sao_Paulo')->format('Y-m-d');
                DB::table($tabela)->where('id', $linha->id)->update(['data' => $dia]);
            }
        }
    }

    public function down(): void
    {
        $desmamas = DB::table('desmamas')->count();
        if ($desmamas > 0) {
            throw new RuntimeException("Não dá para descer: {$desmamas} desmama(s) registrada(s), e descer apagaria o registro de que o desfazer precisa. Nada foi apagado.");
        }
        foreach (self::TABELAS as $tabela) {
            $comAntes = DB::table($tabela)->whereNotNull('antes')->count();
            if ($comAntes > 0) {
                throw new RuntimeException("Não dá para descer: {$comAntes} mudança(s) em {$tabela} com o valor de antes, e descer apagaria o registro de que o desfazer precisa. Nada foi apagado.");
            }
        }

        foreach (array_reverse(self::TABELAS) as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->dropColumn(['data', 'antes']);
            });
        }

        Schema::dropIfExists('desmamas');
    }
};
