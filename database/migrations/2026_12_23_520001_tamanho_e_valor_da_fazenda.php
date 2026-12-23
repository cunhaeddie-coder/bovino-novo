<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18): o tamanho e o valor da propriedade nas configurações da fazenda. Nascem em branco (INV-070).
// As áreas são guardadas em hectares, com 6 casas: o digitado na unidade da fazenda (2 casas) vezes os hectares da unidade
// (4 casas) cabe sem arredondar. `valor_propriedade_mes` é o mês e o ano da avaliação, "AAAA-MM".
// O down() PARA, sem apagar nada (LC2.35), quando alguma fazenda já informou um deles.
return new class extends Migration
{
    private const COLUNAS = ['area_total_ha', 'area_pasto_ha', 'area_outras_ha', 'valor_propriedade', 'valor_propriedade_mes'];

    public function up(): void
    {
        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            $table->decimal('area_total_ha', 16, 6)->nullable();
            $table->decimal('area_pasto_ha', 16, 6)->nullable();
            $table->decimal('area_outras_ha', 16, 6)->nullable();
            $table->decimal('valor_propriedade', 14, 2)->nullable();
            $table->string('valor_propriedade_mes', 7)->nullable();
        });
    }

    public function down(): void
    {
        $informadas = DB::table('configuracoes_fazenda')->where(function ($consulta) {
            foreach (self::COLUNAS as $coluna) {
                $consulta->orWhereNotNull($coluna);
            }
        })->count();
        if ($informadas > 0) {
            throw new RuntimeException("Não dá para descer: {$informadas} fazenda(s) com o tamanho ou o valor da propriedade nas Configurações, e descer os apagaria. Nada foi apagado.");
        }

        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            $table->dropColumn(self::COLUNAS);
        });
    }
};
