<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 1 (DE9, DE14): `numero_pagamento` conta quantas vezes a parcela foi paga
// (0 nunca; a migração põe 1 nas que já estão pagas) e `cancelada_em` (instante) tira a
// parcela de Pendentes. Nada gravado muda: o pagamento 1 mantém a chave de antes.
// O down() PARA, sem apagar nada, se o estado não cabe sem as colunas: parcela paga mais
// de uma vez (inclusive a paga uma vez e desfeita, cujo próximo pagamento seria o 2º) ou
// parcela cancelada.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->unsignedSmallInteger('numero_pagamento')->default(0);
            $table->dateTime('cancelada_em')->nullable();
        });

        DB::table('formas_pagamento')->whereNotNull('pago_em')->update(['numero_pagamento' => 1]);
    }

    public function down(): void
    {
        $maisDeUma = DB::table('formas_pagamento')
            ->where(fn ($q) => $q->where('numero_pagamento', '>', 1)->orWhere(fn ($q) => $q->where('numero_pagamento', 1)->whereNull('pago_em')))
            ->count();
        if ($maisDeUma > 0) {
            throw new RuntimeException("Não dá para descer: {$maisDeUma} parcela(s) foi paga e desfeita ou paga mais de uma vez, e esse estado não cabe sem a coluna numero_pagamento. Nada foi apagado.");
        }

        $canceladas = DB::table('formas_pagamento')->whereNotNull('cancelada_em')->count();
        if ($canceladas > 0) {
            throw new RuntimeException("Não dá para descer: {$canceladas} parcela(s) cancelada(s), e esse estado não cabe sem a coluna cancelada_em. Nada foi apagado.");
        }

        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropColumn(['numero_pagamento', 'cancelada_em']);
        });
    }
};
