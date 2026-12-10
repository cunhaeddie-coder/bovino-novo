<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 3 / DA2 (08/12/2026), migração 4 — papéis com começo e fim, fazenda apagada e quem registrou o evento.
//  - papeis: quem concedeu, quando e por quem foi encerrado e por quê; `ativo` é `true` (ativo) ou NULL (encerrado),
//    nunca `false`, e a UNIQUE (usuario_id, fazenda_id, ativo) deixa só um papel ativo por pessoa e fazenda (o NULL
//    fica fora da UNIQUE, então as linhas encerradas se acumulam).
//  - fazendas: apagada_em e apagada_por_id.
//  - eventos_dominio: usuario_id (os antigos ficam "autor não registrado").
// Antes de mudar qualquer coisa, a migração confere os papéis que existem; se algum não for `dono` ou `gerente`, ou se a
// mesma pessoa tiver duas linhas na mesma fazenda, ela para com uma mensagem clara e não muda nada.
return new class extends Migration
{
    public function up(): void
    {
        $fora = DB::table('papeis')->whereNotIn('papel', ['dono', 'gerente'])->select('papel')->distinct()->pluck('papel')->all();
        if ($fora !== []) {
            throw new RuntimeException('Migração dos papéis parada, nada foi mudado: há papel que não é dono nem gerente ('.implode(', ', $fora).'). Acerte esses papéis antes de migrar.');
        }

        $repetidos = DB::table('papeis')->select('usuario_id', 'fazenda_id')->groupBy('usuario_id', 'fazenda_id')->havingRaw('COUNT(*) > 1')->get();
        if ($repetidos->isNotEmpty()) {
            $pares = $repetidos->map(fn ($linha) => "pessoa {$linha->usuario_id} na fazenda {$linha->fazenda_id}")->implode('; ');
            throw new RuntimeException("Migração dos papéis parada, nada foi mudado: a mesma pessoa tem mais de um papel na mesma fazenda ({$pares}). Deixe um só por pessoa e fazenda antes de migrar.");
        }

        Schema::table('papeis', function (Blueprint $table) {
            $table->foreignId('concedido_por_id')->nullable()->constrained('usuarios');
            $table->timestamp('encerrado_em')->nullable();
            $table->foreignId('encerrado_por_id')->nullable()->constrained('usuarios');
            $table->string('motivo_encerramento', 20)->nullable();
            $table->boolean('ativo')->nullable()->default(true);

            $table->unique(['usuario_id', 'fazenda_id', 'ativo']);
        });

        Schema::table('fazendas', function (Blueprint $table) {
            $table->timestamp('apagada_em')->nullable();
            $table->foreignId('apagada_por_id')->nullable()->constrained('usuarios');
        });

        Schema::table('eventos_dominio', function (Blueprint $table) {
            $table->foreignId('usuario_id')->nullable()->constrained('usuarios');
        });
    }

    public function down(): void
    {
        Schema::table('eventos_dominio', function (Blueprint $table) {
            $table->dropForeign(['usuario_id']);
        });
        Schema::table('eventos_dominio', function (Blueprint $table) {
            $table->dropColumn('usuario_id');
        });

        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropForeign(['apagada_por_id']);
        });
        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropColumn(['apagada_em', 'apagada_por_id']);
        });

        // O desenho antigo não tem papel encerrado: a linha que ficasse devolveria o acesso a quem saiu ou foi tirado.
        DB::table('papeis')->whereNull('ativo')->delete();

        Schema::table('papeis', function (Blueprint $table) {
            $table->dropForeign(['concedido_por_id']);
            $table->dropForeign(['encerrado_por_id']);
        });
        // No MySQL as chaves estrangeiras de usuario_id e fazenda_id usam índices: a UNIQUE sai depois de existir o índice antigo
        // (usuario_id, fazenda_id) e o da chave de fazenda_id.
        Schema::table('papeis', function (Blueprint $table) {
            $table->dropUnique(['usuario_id', 'fazenda_id', 'ativo']);
        });
        Schema::table('papeis', function (Blueprint $table) {
            $table->dropColumn(['concedido_por_id', 'encerrado_em', 'encerrado_por_id', 'motivo_encerramento', 'ativo']);
        });
    }
};
