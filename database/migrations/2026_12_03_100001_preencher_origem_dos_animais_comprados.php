<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// DA9 (etapa 2, item 3) — migração de DADOS, não de schema: todo animal com
// item de compra e origem nula passa a ser "comprado". Deriva de fato já
// gravado (o item da compra), então não inventa nada; animal que já tem outra
// origem não é tocado. Idempotente: rodar de novo não muda nada.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('animais')
            ->whereNull('tipo_origem')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('compra_itens')->whereColumn('compra_itens.animal_id', 'animais.id'))
            ->update(['tipo_origem' => 'comprado']);
    }

    public function down(): void
    {
        // Dado derivado de fato gravado (o item da compra continua lá): voltar
        // não perde nada, então não há o que desfazer.
    }
};
