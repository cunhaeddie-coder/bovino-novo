<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 6 (DE14, LFR1; FM2 = A, FM3 = A). O pedido de frete completo, o cadastro do motorista e o lance que se retira.
//  - `ordens_frete`: a origem e o destino (cidade e UF), o nome do destino, as cabeças, o sexo e a categoria (os dois nulos = animais
//    misturados), a data desejada, a observação, o "Feito em" (dia), o "Onde embarcar" e o telefone de contato (FM3). Tudo nulo: os
//    pedidos antigos não têm, e nada gravado é convertido.
//  - `motoristas`: a CNH, a placa, o telefone, a cidade, a UF e o motivo da reprovação (LFR4). O CPF é o `documento` que já existe.
//  - `propostas_frete`: `retirada_em`, `pendente` (gerada: 1 quando o lance está pendente, senão nula) com
//    `UNIQUE(ordem_frete_id, motorista_id, pendente)` (um lance pendente por motorista e pedido, no banco) e a `chave_idempotencia`
//    do reenvio do lance, com `UNIQUE(motorista_id, chave_idempotencia)` (LFR3).
//  - `comissoes_plataforma.cancelada_em` (FM2 = A): a comissão do frete desfeito fica cancelada.
// O down() PARA, sem apagar nada, se houver fato dos que só existem com as colunas novas: lance retirado (o código antigo não conhece o
// estado), lance com chave, desfazer do tipo `frete_contratacao`, comissão cancelada, pedido com os campos novos ou motorista com os dados novos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens_frete', function (Blueprint $table) {
            $table->string('origem_cidade', 80)->nullable();
            $table->string('origem_uf', 2)->nullable();
            $table->string('destino_cidade', 80)->nullable();
            $table->string('destino_uf', 2)->nullable();
            $table->string('destino_nome', 80)->nullable();
            $table->unsignedSmallInteger('cabecas')->nullable();
            $table->string('sexo', 10)->nullable();
            $table->string('categoria', 20)->nullable();
            $table->date('data_desejada')->nullable();
            $table->string('observacao', 300)->nullable();
            $table->date('feito_em')->nullable();
            $table->string('embarque', 200)->nullable();
            $table->string('telefone_contato', 20)->nullable();
        });

        Schema::table('motoristas', function (Blueprint $table) {
            $table->string('cnh', 11)->nullable();
            $table->string('placa', 7)->nullable();
            $table->string('telefone', 20)->nullable();
            $table->string('cidade', 80)->nullable();
            $table->string('uf', 2)->nullable();
            $table->string('motivo_reprovacao', 200)->nullable();
        });

        // O SQLite (a suíte) não acrescenta coluna guardada a tabela com linhas; lá ela é virtual, com o mesmo índice único.
        $guardada = Schema::getConnection()->getDriverName() !== 'sqlite';
        Schema::table('propostas_frete', function (Blueprint $table) use ($guardada) {
            $table->dateTime('retirada_em')->nullable();
            $table->string('chave_idempotencia', 80)->nullable();
            $gerada = $table->unsignedTinyInteger('pendente')->nullable();
            $expressao = "CASE WHEN status = 'pendente' THEN 1 ELSE NULL END";
            $guardada ? $gerada->storedAs($expressao) : $gerada->virtualAs($expressao);
        });

        Schema::table('propostas_frete', function (Blueprint $table) {
            $table->unique(['ordem_frete_id', 'motorista_id', 'pendente'], 'propostas_frete_um_pendente_unique');
            $table->unique(['motorista_id', 'chave_idempotencia'], 'propostas_frete_motorista_chave_unique');
        });

        Schema::table('comissoes_plataforma', function (Blueprint $table) {
            $table->dateTime('cancelada_em')->nullable();
        });
    }

    public function down(): void
    {
        $retirados = DB::table('propostas_frete')->where('status', 'retirada')->count();
        $comChave = DB::table('propostas_frete')->whereNotNull('chave_idempotencia')->count();
        $desfeitos = DB::table('desfazeres')->where('tipo', 'frete_contratacao')->count();
        $comissoesCanceladas = DB::table('comissoes_plataforma')->whereNotNull('cancelada_em')->count();
        $pedidos = DB::table('ordens_frete')->where(fn ($q) => $q->whereNotNull('origem_cidade')->orWhereNotNull('destino_cidade')->orWhereNotNull('cabecas')
            ->orWhereNotNull('data_desejada')->orWhereNotNull('feito_em')->orWhereNotNull('embarque'))->count();
        $motoristas = DB::table('motoristas')->where(fn ($q) => $q->whereNotNull('cnh')->orWhereNotNull('placa')->orWhereNotNull('telefone')
            ->orWhereNotNull('cidade')->orWhereNotNull('motivo_reprovacao'))->count();

        $motivos = [];
        if ($retirados > 0) {
            $motivos[] = "{$retirados} lance(s) retirado(s)";
        }
        if ($comChave > 0) {
            $motivos[] = "{$comChave} lance(s) com a chave de reenvio";
        }
        if ($desfeitos > 0) {
            $motivos[] = "{$desfeitos} contratação(ões) de frete desfeita(s)";
        }
        if ($comissoesCanceladas > 0) {
            $motivos[] = "{$comissoesCanceladas} comissão(ões) de frete cancelada(s)";
        }
        if ($pedidos > 0) {
            $motivos[] = "{$pedidos} pedido(s) de frete com origem, destino, data ou local de embarque";
        }
        if ($motoristas > 0) {
            $motivos[] = "{$motoristas} cadastro(s) de motorista com CNH, placa, telefone, cidade ou motivo de reprovação";
        }
        if ($motivos !== []) {
            throw new RuntimeException('Não dá para descer: há '.implode(', ', $motivos).', e descer apagaria o registro. Nada foi apagado.');
        }

        Schema::table('comissoes_plataforma', function (Blueprint $table) {
            $table->dropColumn('cancelada_em');
        });

        // Antes das colunas, os índices únicos. No MySQL, os dois únicos são os índices que as chaves estrangeiras usam (os de nascença sumiram
        // quando eles entraram): sem devolver um índice comum a cada uma, o drop dá 1553. A prova MF6, no MySQL, achou isto.
        Schema::table('propostas_frete', function (Blueprint $table) {
            if (! Schema::hasIndex('propostas_frete', 'propostas_frete_ordem_frete_id_index')) {
                $table->index('ordem_frete_id', 'propostas_frete_ordem_frete_id_index');
            }
            if (! Schema::hasIndex('propostas_frete', 'propostas_frete_motorista_id_index')) {
                $table->index('motorista_id', 'propostas_frete_motorista_id_index');
            }
        });
        Schema::table('propostas_frete', function (Blueprint $table) {
            $table->dropUnique('propostas_frete_um_pendente_unique');
            $table->dropUnique('propostas_frete_motorista_chave_unique');
        });
        Schema::table('propostas_frete', function (Blueprint $table) {
            $table->dropColumn(['pendente', 'chave_idempotencia', 'retirada_em']);
        });

        Schema::table('motoristas', function (Blueprint $table) {
            $table->dropColumn(['cnh', 'placa', 'telefone', 'cidade', 'uf', 'motivo_reprovacao']);
        });

        Schema::table('ordens_frete', function (Blueprint $table) {
            $table->dropColumn([
                'origem_cidade', 'origem_uf', 'destino_cidade', 'destino_uf', 'destino_nome', 'cabecas', 'sexo', 'categoria',
                'data_desejada', 'observacao', 'feito_em', 'embarque', 'telefone_contato',
            ]);
        });
    }
};
