<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18): as idades do rebanho (a faixa da desmama e a idade do boi) e os dias do parto até a inseminação.
// Nascem com os números aprovados pelo produtor (PL1 = A, a exceção da INV-070), na linha nova e na que já existe.
// A fazenda sem linha lê os mesmos números pelo `ConfiguracaoFazenda::PADRAO_IDADES`.
// O down() PARA, sem apagar nada (LC2.35), quando alguma fazenda mudou um deles.
return new class extends Migration
{
    private const PADRAO = ['desmama_de_meses' => 6, 'desmama_ate_meses' => 10, 'boi_aos_meses' => 24, 'dias_ate_inseminar' => 45];

    public function up(): void
    {
        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            foreach (self::PADRAO as $coluna => $valor) {
                $table->unsignedSmallInteger($coluna)->default($valor);
            }
        });
    }

    public function down(): void
    {
        $mudadas = DB::table('configuracoes_fazenda')->where(function ($consulta) {
            foreach (self::PADRAO as $coluna => $valor) {
                $consulta->orWhere($coluna, '!=', $valor);
            }
        })->count();
        if ($mudadas > 0) {
            throw new RuntimeException("Não dá para descer: {$mudadas} fazenda(s) mudaram as idades do rebanho ou os dias até a inseminação, e descer apagaria o que elas gravaram. Nada foi apagado.");
        }

        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            $table->dropColumn(array_keys(self::PADRAO));
        });
    }
};
