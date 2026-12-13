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
// LC9: a parcela dividida pelo animal pode ter a diferença do pagamento 1 e a do pagamento 2.
// `diferenca_do_pagamento` guarda o número do pagamento que gerou a diferença (nula sem
// diferença; a migração põe 1 nas que existem) e o `UNIQUE(diferenca_de_forma_pagamento_id)`
// vira `UNIQUE(diferenca_de_forma_pagamento_id, diferenca_do_pagamento)`. O composto nasce ANTES
// de o simples cair (a chave estrangeira precisa de índice, MySQL 1553) e o down() faz o contrário.
// O nome do composto é curto de propósito: o padrão do Laravel passa dos 64 caracteres do MySQL.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->unsignedSmallInteger('numero_pagamento')->default(0);
            $table->dateTime('cancelada_em')->nullable();
            $table->unsignedSmallInteger('diferenca_do_pagamento')->nullable();
        });

        DB::table('formas_pagamento')->whereNotNull('pago_em')->update(['numero_pagamento' => 1]);
        DB::table('formas_pagamento')->whereNotNull('diferenca_de_forma_pagamento_id')->update(['diferenca_do_pagamento' => 1]);

        // O composto primeiro: a chave estrangeira da diferença segue com índice para usar.
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->unique(['diferenca_de_forma_pagamento_id', 'diferenca_do_pagamento'], 'formas_pagamento_diferenca_pagamento_unique');
        });
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropUnique(['diferenca_de_forma_pagamento_id']);
        });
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

        $deOutroPagamento = DB::table('formas_pagamento')->where('diferenca_do_pagamento', '>', 1)->count();
        if ($deOutroPagamento > 0) {
            throw new RuntimeException("Não dá para descer: {$deOutroPagamento} diferença(s) da troca nasceu(ceram) de um pagamento depois do 1º, e não cabe sem a coluna diferenca_do_pagamento. Nada foi apagado.");
        }

        // O simples volta antes de o composto cair (MySQL 1553); o composto cai antes da coluna.
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->unique('diferenca_de_forma_pagamento_id');
        });
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropUnique('formas_pagamento_diferenca_pagamento_unique');
        });
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropColumn(['numero_pagamento', 'cancelada_em', 'diferenca_do_pagamento']);
        });
    }
};
