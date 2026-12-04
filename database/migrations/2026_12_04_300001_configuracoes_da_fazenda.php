<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etapa 2, itens 6 e 7 (DAp3, migração C): as configurações da fazenda. Só
// acrescenta tabelas; nada vem preenchido (INV-070): a linha da configuração
// nasce na primeira gravação, e os tipos de pastagem e o histórico começam vazios.
//  - configuracoes_fazenda: uma linha por fazenda, tudo anulável;
//  - tipos_pastagem: a lista da fazenda, com arquivar;
//  - configuracao_fazenda_historico: o antes e o depois de cada mudança.
// Cada tabela confere antes de criar, para um 2º up() não dar "already exists".
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('configuracoes_fazenda')) {
            Schema::create('configuracoes_fazenda', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->unique()->constrained('fazendas');
                $table->string('unidade_area', 20)->nullable();
                $table->string('unidade_area_nome', 40)->nullable();
                $table->decimal('unidade_area_hectares', 8, 4)->nullable();
                $table->string('capacidade_estacao', 10)->nullable();
                $table->json('meses_seca')->nullable();
                $table->decimal('conta_bezerro', 3, 2)->nullable();
                $table->decimal('conta_jovem', 3, 2)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tipos_pastagem')) {
            Schema::create('tipos_pastagem', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->constrained('fazendas');
                $table->string('nome', 60);
                $table->timestamp('arquivado_em')->nullable();
                $table->timestamps();

                $table->unique(['fazenda_id', 'nome']);
                $table->index(['fazenda_id', 'arquivado_em']);
            });
        }

        if (! Schema::hasTable('configuracao_fazenda_historico')) {
            Schema::create('configuracao_fazenda_historico', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->constrained('fazendas');
                $table->foreignId('usuario_id')->constrained('usuarios');
                $table->string('assunto', 20);
                $table->json('alteracoes');
                $table->string('chave_idempotencia');
                $table->timestamp('created_at')->nullable();

                $table->unique(['fazenda_id', 'chave_idempotencia'], 'config_fazenda_hist_fazenda_chave_unique');
            });
        }
    }

    // As tabelas saem pela ordem inversa; a migração D (piquetes) desce antes
    // desta, porque o piquete aponta para tipos_pastagem.
    public function down(): void
    {
        Schema::dropIfExists('configuracao_fazenda_historico');
        Schema::dropIfExists('tipos_pastagem');
        Schema::dropIfExists('configuracoes_fazenda');
    }
};
