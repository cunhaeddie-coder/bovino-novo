<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 3 (DQ13-R, pontos 3 e 4): a verificação automática, só com declarações.
//  - `envios_de_verificacao`: o envio aprovado, só de inserir, com o texto exato das duas declarações.
//  - `suspensoes_de_verificacao`: cada suspensão guardada; a reativação preenche as duas colunas dela.
//  - As verificações de antes, sem declaração, voltam a `nao_enviada`. Nenhuma linha é apagada e o motivo da reprovação fica.
// O down() devolve `reprovado` a quem tem `motivo_reprovacao` e `aprovado` aos outros, e PARA, sem mexer em nada, se já houver
// envio ou suspensão.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envios_de_verificacao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('titular_id')->constrained('titulares');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('nome', 150);
            $table->string('tipo_documento', 4);
            $table->string('documento', 14);
            $table->text('declaracao_uso');
            $table->text('declaracao_ibama');
            $table->dateTime('enviado_em');
            $table->string('chave_idempotencia', 80);
            $table->timestamps();

            $table->unique(['titular_id', 'chave_idempotencia']);
        });

        Schema::create('suspensoes_de_verificacao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('titular_id')->constrained('titulares');
            $table->foreignId('envio_id')->constrained('envios_de_verificacao');
            $table->string('motivo', 30);
            $table->dateTime('suspensa_em');
            $table->foreignId('suspensa_por_usuario_id')->constrained('usuarios');
            $table->dateTime('reativada_em')->nullable();
            $table->foreignId('reativada_por_usuario_id')->nullable()->constrained('usuarios');
            $table->timestamps();
        });

        DB::table('kycs')->whereIn('status', ['aprovado', 'reprovado'])->update(['status' => 'nao_enviada']);
    }

    public function down(): void
    {
        $envios = DB::table('envios_de_verificacao')->count();
        $suspensoes = DB::table('suspensoes_de_verificacao')->count();
        if ($envios > 0 || $suspensoes > 0) {
            throw new RuntimeException("Não dá para descer: há {$envios} envio(s) de verificação e {$suspensoes} suspensão(ões), e descer apagaria o registro. Nada foi apagado.");
        }

        DB::table('kycs')->where('status', 'nao_enviada')->whereNotNull('motivo_reprovacao')->update(['status' => 'reprovado']);
        DB::table('kycs')->where('status', 'nao_enviada')->update(['status' => 'aprovado']);

        Schema::dropIfExists('suspensoes_de_verificacao');
        Schema::dropIfExists('envios_de_verificacao');
    }
};
