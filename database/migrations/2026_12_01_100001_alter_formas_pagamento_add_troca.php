<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 1d / DA26 (01/12/2026) — valor do animal na troca e a diferença.
//  - valor_troca: quanto o animal valeu nesta troca (V). Parcelas já pagas em
//    espécie recebem valor_liquidado_reais: no modelo antigo a venda/compra do
//    animal foi gravada por esse valor, então é o fato.
//  - diferenca_de_forma_pagamento_id: a parcela cuja troca esta diferença
//    acerta. O UNIQUE é a barreira do banco contra uma segunda diferença da
//    mesma troca.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->decimal('valor_troca', 14, 2)->nullable()->after('animal_id');
            $table->foreignId('diferenca_de_forma_pagamento_id')->nullable()->after('valor_troca')
                ->constrained('formas_pagamento');
            $table->unique('diferenca_de_forma_pagamento_id');
        });

        DB::table('formas_pagamento')
            ->where('meio_liquidacao', 'especie')
            ->whereNotNull('pago_em')
            ->update(['valor_troca' => DB::raw('valor_liquidado_reais')]);
    }

    public function down(): void
    {
        // Dado derivado da liquidação: remover as colunas não perde nenhum
        // fato (a parcela, a venda/compra e o evento continuam).
        // No MySQL o índice único sustenta a chave estrangeira: a chave sai primeiro, senão
        // o dropUnique falha com 1553 (prova T57, spike 007; a suíte em SQLite não pega).
        Schema::table('formas_pagamento', function (Blueprint $table) {
            $table->dropForeign(['diferenca_de_forma_pagamento_id']);
            // Com a migração 2026_12_15_100002 no ar, o índice é o composto com `diferenca_do_pagamento`
            // (E4, LC9) e o simples não existe: cai o que existir.
            $indices = array_column(Schema::getIndexes('formas_pagamento'), 'name');
            if (in_array('formas_pagamento_diferenca_pagamento_unique', $indices, true)) {
                $table->dropUnique('formas_pagamento_diferenca_pagamento_unique');
            }
            if (in_array('formas_pagamento_diferenca_de_forma_pagamento_id_unique', $indices, true)) {
                $table->dropUnique(['diferenca_de_forma_pagamento_id']);
            }
            $table->dropColumn(['diferenca_de_forma_pagamento_id', 'valor_troca']);
        });
    }
};
