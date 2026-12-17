<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 3 (PA3 a PA5, DE14): o arrendamento passa a guardar as parcelas que combinou.
//  - `valor_parcela` (decimal 14,2, nulo): o contrato antigo fica nulo (a divisão antiga só o comando
//    `arrendamentos:completar-parcelas` usa).
//  - `numero_parcelas` (smallint sem sinal): nas linhas que existem, preenchido pela conta antiga,
//    truncada: `max(1, diffInMonths|diffInYears)` entre início e fim.
//  - `primeiro_vencimento` (dia, nulo).
//  - `parcelas_antes` (smallint sem sinal, padrão 0): as parcelas já pagas fora do Bovino, sem linha.
// O down() PARA, sem apagar nada, se houver contrato com `parcelas_antes > 0`: o código antigo
// geraria de novo as parcelas que já foram pagas fora.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('arrendamentos', function (Blueprint $table) {
            $table->decimal('valor_parcela', 14, 2)->nullable();
            $table->unsignedSmallInteger('numero_parcelas')->default(1);
            $table->date('primeiro_vencimento')->nullable();
            $table->unsignedSmallInteger('parcelas_antes')->default(0);
        });

        foreach (DB::table('arrendamentos')->get(['id', 'periodicidade', 'data_inicio', 'data_fim']) as $linha) {
            $inicio = Carbon::parse($linha->data_inicio)->startOfDay();
            $fim = Carbon::parse($linha->data_fim)->startOfDay();
            $total = $linha->periodicidade === 'anual' ? $inicio->diffInYears($fim) : $inicio->diffInMonths($fim);

            DB::table('arrendamentos')->where('id', $linha->id)->update([
                'numero_parcelas' => max(1, (int) $total),
            ]);
        }
    }

    public function down(): void
    {
        $comParcelasAntes = DB::table('arrendamentos')->where('parcelas_antes', '>', 0)->count();
        if ($comParcelasAntes > 0) {
            throw new RuntimeException("Não dá para descer: {$comParcelasAntes} contrato(s) de arrendamento com parcelas já pagas antes do Bovino, e o código antigo geraria essas parcelas de novo. Nada foi apagado.");
        }

        Schema::table('arrendamentos', function (Blueprint $table) {
            $table->dropColumn(['valor_parcela', 'numero_parcelas', 'primeiro_vencimento', 'parcelas_antes']);
        });
    }
};
