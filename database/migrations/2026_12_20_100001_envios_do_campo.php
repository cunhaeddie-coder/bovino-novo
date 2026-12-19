<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 7 (DE14, DE16, LVQ4): o vaqueiro e a tela de campo.
//  - `envios_campo`: o que a tela de campo manda (uma pesagem ou uma ocorrência). A chave é a do aparelho (UUID, sem ":");
//    `dia` é o dia do fato; `conteudo` (JSON) traz as pesagens ou o texto; `alvo_tipo` (`animal`, `lote`, `piquete` ou `outro`) e
//    `alvo_id` (nulo em `outro` e na pesagem) dizem sobre o quê é a ocorrência, para a ficha, o lote e o piquete lerem por aqui;
//    `terminado_em` é o instante do aparelho no "Terminar" ou no "Enviar"; `rodada` começa em 1 e soma 1 a cada volta para
//    "A validar" (VC4); `resolvido_por` e `resolvido_em` valem para todo desfecho; `motivo_descarte` (até 200) e `texto` (até 500)
//    ficam fora do JSON; `juntado_a_id` e (`fato_tipo`, `fato_id`) dizem o que o envio virou.
//    `UNIQUE(fazenda_id, chave_idempotencia)` e os índices das quatro leituras (A validar e Resolvidos, a ficha, o "a partir do
//    relato" e "Meus envios").
//  - `envio_fotos`: até 3 por envio (`ordem` de 1 a 3), com o caminho, os bytes e o tipo; `UNIQUE(envio_id, ordem)`. Sem `fazenda_id`:
//    a foto se lê pelo envio. Os arquivos moram no disco `campo` (privado).
// O down() PARA, sem apagar nada, se houver um envio (o código antigo não o lê); senão derruba as duas tabelas. Os arquivos que
// ficaram no disco `campo` (`storage/app/private/campo`) não se apagam por aqui.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envios_campo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('tipo', 12);
            $table->string('chave_idempotencia', 80);
            $table->date('dia');
            $table->json('conteudo');
            $table->string('alvo_tipo', 10)->nullable();
            $table->unsignedBigInteger('alvo_id')->nullable();
            $table->dateTime('terminado_em')->nullable();
            $table->string('situacao', 12)->default('a_validar');
            $table->unsignedSmallInteger('rodada')->default(1);
            $table->foreignId('resolvido_por')->nullable()->constrained('usuarios');
            $table->dateTime('resolvido_em')->nullable();
            $table->string('motivo_descarte', 200)->nullable();
            $table->string('texto', 500)->nullable();
            $table->foreignId('juntado_a_id')->nullable()->constrained('envios_campo');
            $table->string('fato_tipo', 30)->nullable();
            $table->unsignedBigInteger('fato_id')->nullable();
            $table->timestamps();

            $table->unique(['fazenda_id', 'chave_idempotencia'], 'envios_campo_fazenda_chave_unique');
            $table->index(['fazenda_id', 'situacao', 'created_at'], 'envios_campo_fazenda_situacao_index');
            $table->index(['fazenda_id', 'alvo_tipo', 'alvo_id'], 'envios_campo_alvo_index');
            $table->index(['fato_tipo', 'fato_id'], 'envios_campo_fato_index');
            $table->index(['usuario_id', 'created_at'], 'envios_campo_usuario_index');
        });

        Schema::create('envio_fotos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('envio_id')->constrained('envios_campo');
            $table->unsignedTinyInteger('ordem');
            $table->string('caminho');
            $table->unsignedInteger('bytes');
            $table->string('tipo', 10);
            $table->timestamps();

            $table->unique(['envio_id', 'ordem'], 'envio_fotos_envio_ordem_unique');
        });
    }

    public function down(): void
    {
        $envios = DB::table('envios_campo')->count();
        if ($envios > 0) {
            throw new RuntimeException("Não dá para descer: {$envios} envio(s) do campo registrado(s), e o código antigo não os lê. Nada foi apagado. As fotos ficam em storage/app/private/campo.");
        }

        Schema::dropIfExists('envio_fotos');
        Schema::dropIfExists('envios_campo');
    }
};
