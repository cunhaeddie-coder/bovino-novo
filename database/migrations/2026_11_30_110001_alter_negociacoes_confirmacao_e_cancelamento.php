<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCHEMA-CONTRATO-MARKETPLACE.md §11 (30/11/2026, "Tudo na 2ª confirmação").
// Quem confirmou cada lado fica gravado (autoriza VendaService/CompraService
// na 2ª confirmação); recusa e cancelamento ganham data, fazenda e motivo.
// Todas anuláveis: aditiva, sem efeito nas negociações antigas.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('negociacoes', function (Blueprint $table) {
            $table->foreignId('confirmado_vendedor_por')->nullable()->constrained('usuarios');
            $table->foreignId('confirmado_comprador_por')->nullable()->constrained('usuarios');
            $table->dateTime('recusada_em')->nullable();
            $table->dateTime('cancelada_em')->nullable();
            $table->foreignId('cancelada_por_fazenda_id')->nullable()->constrained('fazendas');
            $table->string('motivo_cancelamento')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('negociacoes', function (Blueprint $table) {
            $table->dropForeign(['confirmado_vendedor_por']);
            $table->dropForeign(['confirmado_comprador_por']);
            $table->dropForeign(['cancelada_por_fazenda_id']);
            $table->dropColumn([
                'confirmado_vendedor_por', 'confirmado_comprador_por', 'recusada_em',
                'cancelada_em', 'cancelada_por_fazenda_id', 'motivo_cancelamento',
            ]);
        });
    }
};
