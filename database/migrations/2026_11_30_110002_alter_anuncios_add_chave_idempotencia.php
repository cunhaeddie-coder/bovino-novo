<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Achado C12 (30/11/2026): publicar um anúncio não tinha chave de
// idempotência, então o reenvio criava um segundo anúncio. Anulável para os
// anúncios antigos; única por fazenda (vários NULL são permitidos).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('anuncios', function (Blueprint $table) {
            $table->string('chave_idempotencia')->nullable();
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });
    }

    public function down(): void
    {
        Schema::table('anuncios', function (Blueprint $table) {
            $table->dropUnique(['fazenda_id', 'chave_idempotencia']);
            $table->dropColumn('chave_idempotencia');
        });
    }
};
