<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Item do parto (DPA5): `nascimentos.prematuro`, booleano, não nulo, padrão false. Os nascimentos que já existem ficam com false.
// A coluna é gravada só na criação (o nascimento é imutável, INV-026). O down() PARA, sem apagar nada, se algum nascimento for
// prematuro: descer apagaria a marca.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nascimentos', function (Blueprint $table) {
            $table->boolean('prematuro')->default(false);
        });
    }

    public function down(): void
    {
        $prematuros = DB::table('nascimentos')->where('prematuro', true)->count();
        if ($prematuros > 0) {
            throw new RuntimeException("Não dá para descer: {$prematuros} nascimento(s) marcado(s) como prematuro, e descer apagaria a marca. Nada foi apagado.");
        }

        Schema::table('nascimentos', function (Blueprint $table) {
            $table->dropColumn('prematuro');
        });
    }
};
