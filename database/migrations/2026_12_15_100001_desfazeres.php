<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 1 (DE3, DE14): o registro do desfazer, uma tabela só. Só acrescenta.
// `UNIQUE(tipo, registro_id, ocorrencia)` é o "uma vez", no banco (ocorrencia = 1, ou o
// número do pagamento desfeito); `UNIQUE(fazenda_id, chave_idempotencia)` é o reenvio. A
// lista de `tipo` e a conferência da fazenda do registro ficam na guarda do modelo
// `Desfazer`. Sem `updated_at`: a linha nasce e não muda. A obrigação a receber que um
// desfazer cria (a compra desfeita, DE11) aponta para a linha por `desfazer_id`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desfazeres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->string('tipo', 40);
            $table->unsignedBigInteger('registro_id');
            $table->unsignedInteger('ocorrencia')->default(1);
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->text('motivo')->nullable();
            $table->json('detalhe')->nullable();
            $table->string('chave_idempotencia');
            $table->timestamp('created_at')->nullable();

            $table->unique(['tipo', 'registro_id', 'ocorrencia']);
            $table->unique(['fazenda_id', 'chave_idempotencia']);
        });

        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->foreignId('desfazer_id')->nullable()->constrained('desfazeres');
        });
    }

    public function down(): void
    {
        // A chave estrangeira sai antes da coluna (MySQL 1553), e a coluna antes da tabela.
        Schema::table('obrigacoes_financeiras', function (Blueprint $table) {
            $table->dropConstrainedForeignId('desfazer_id');
        });

        Schema::dropIfExists('desfazeres');
    }
};
