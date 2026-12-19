<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 5 (DE14, DE18, LSV1; SV1 e SV6 = A). A separação e a GTA ganham o cancelamento com o motivo; a separação ganha o valor
// final, o nome do comprador e o `gta_id` (a separação que virou GTA). Tudo nulo: o que já está gravado não é convertido. Sem tabela
// nova.
// O down() PARA, sem apagar nada, se houver separação ou GTA cancelada, separação com comprador ou GTA, ou linha em `desfazeres` dos
// tipos novos: descer apagaria o fato.
return new class extends Migration
{
    private const TIPOS_NOVOS = ['gta_conclusao', 'gta_cancelamento', 'separacao_cancelamento'];

    public function up(): void
    {
        Schema::table('gtas', function (Blueprint $table) {
            $table->dateTime('cancelada_em')->nullable();
            $table->string('motivo_cancelamento', 120)->nullable();
        });

        Schema::table('separacoes_venda', function (Blueprint $table) {
            $table->dateTime('cancelada_em')->nullable();
            $table->string('motivo_cancelamento', 120)->nullable();
            $table->decimal('valor_final', 14, 2)->nullable();
            $table->string('comprador', 80)->nullable();
            $table->foreignId('gta_id')->nullable()->constrained('gtas');
        });
    }

    public function down(): void
    {
        $gtasCanceladas = DB::table('gtas')->whereNotNull('cancelada_em')->count();
        $separacoesCanceladas = DB::table('separacoes_venda')->whereNotNull('cancelada_em')->count();
        $comComprador = DB::table('separacoes_venda')->whereNotNull('comprador')->count();
        $viraramGta = DB::table('separacoes_venda')->whereNotNull('gta_id')->count();
        $comValorFinal = DB::table('separacoes_venda')->whereNotNull('valor_final')->count();
        $desfazeres = DB::table('desfazeres')->whereIn('tipo', self::TIPOS_NOVOS)->count();

        $motivos = [];
        if ($gtasCanceladas + $separacoesCanceladas > 0) {
            $motivos[] = ($gtasCanceladas + $separacoesCanceladas).' cancelamento(s) de separação ou de GTA';
        }
        if ($comComprador > 0) {
            $motivos[] = "{$comComprador} separação(ões) com o nome do comprador";
        }
        if ($viraramGta > 0) {
            $motivos[] = "{$viraramGta} separação(ões) que virou(aram) GTA";
        }
        if ($comValorFinal > 0) {
            $motivos[] = "{$comValorFinal} separação(ões) concluída(s) com o valor final";
        }
        if ($desfazeres > 0) {
            $motivos[] = "{$desfazeres} desfazer(es) de GTA ou de separação";
        }
        if ($motivos !== []) {
            throw new RuntimeException('Não dá para descer: há '.implode(', ', $motivos).', e descer apagaria o registro. Nada foi apagado.');
        }

        Schema::table('separacoes_venda', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gta_id');
            $table->dropColumn(['cancelada_em', 'motivo_cancelamento', 'valor_final', 'comprador']);
        });

        Schema::table('gtas', function (Blueprint $table) {
            $table->dropColumn(['cancelada_em', 'motivo_cancelamento']);
        });
    }
};
