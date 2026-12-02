<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// E4 (DA10, DA11), passo 1 de 3, só acrescenta: formar lote não muda o custo.
//  - lotes ganha nome (anulável no banco: o lote antigo é preenchido aqui) e
//    desfeito_em. qtd_animais e custo_aquisicao FICAM, agora anuláveis, e o
//    código novo nunca as lê nem grava (a 2ª migração, do 4b, as tira);
//  - lote_historico: o que cada ação fez, e a idempotência delas;
//  - venda_animal.custo_era_media_do_lote: as vendas antigas de animal de lote
//    gravaram a média do lote como custo; o detalhe da venda continua dizendo isso;
//  - custo próprio para todo animal de lote que ainda não tem.
return new class extends Migration
{
    public function up(): void
    {
        $this->adiarChavesEstrangeirasNoSqlite();

        // Cada passo confere antes de criar: no MySQL a estrutura não volta com a
        // transação, e um 2º up() depois de um preenchimento que falhou não pode
        // dar "Duplicate column".
        Schema::table('lotes', function (Blueprint $table) {
            if (! Schema::hasColumn('lotes', 'nome')) {
                $table->string('nome', 80)->nullable()->after('fazenda_id');
            }
            if (! Schema::hasColumn('lotes', 'desfeito_em')) {
                $table->timestamp('desfeito_em')->nullable()->after('custo_aquisicao');
            }
            $table->unsignedInteger('qtd_animais')->nullable()->change();
            $table->decimal('custo_aquisicao', 14, 2)->nullable()->change();
        });

        if (! Schema::hasTable('lote_historico')) {
            Schema::create('lote_historico', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->constrained('fazendas');
                $table->foreignId('lote_id')->constrained('lotes');
                $table->foreignId('usuario_id')->constrained('usuarios');
                $table->string('tipo', 20);
                $table->json('animal_ids');
                $table->string('chave_idempotencia');
                $table->timestamp('created_at')->nullable();

                $table->unique(['fazenda_id', 'chave_idempotencia']);
                $table->index(['lote_id', 'id']);
            });
        }

        if (! Schema::hasColumn('venda_animal', 'custo_era_media_do_lote')) {
            Schema::table('venda_animal', function (Blueprint $table) {
                $table->boolean('custo_era_media_do_lote')->default(false);
            });
        }

        // Fora da transação e antes dela (DA11, revisão de 02/12): a venda do código de
        // antes trava os animais e depois o lote; se a migração travasse o lote e depois
        // os animais, as duas se cruzariam (deadlock 1213). Uma atualização curta por
        // lote não espera nada e não segura trava depois de terminar.
        DB::table('lotes')->whereNull('nome')->orderBy('id')->each(function ($lote) {
            DB::table('lotes')->where('id', $lote->id)->whereNull('nome')->update(['nome' => 'Lote '.$lote->id]);
        });

        DB::transaction(function () {
            DB::table('lotes')->orderBy('id')->each(function ($lote) {
                $this->daCustoAosAnimaisDoLote($lote);
            });

            // Por último, para pegar também a venda que o código de antes fizer
            // enquanto a migração roda.
            DB::table('venda_animal')
                ->whereIn('animal_id', DB::table('animais')->whereNotNull('lote_id')->select('id'))
                ->update(['custo_era_media_do_lote' => true]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lote_historico');

        // Devolve as duas colunas, recalculadas dos animais ativos do lote. Não
        // anula o custo de animal nenhum: subir de novo só preenche custo nulo.
        DB::table('lotes')->orderBy('id')->each(function ($lote) {
            $ativos = DB::table('animais')->where('lote_id', $lote->id)->where('status', 'ativo');
            DB::table('lotes')->where('id', $lote->id)->update([
                'qtd_animais' => (clone $ativos)->count(),
                'custo_aquisicao' => round((float) (clone $ativos)->sum('custo_aquisicao'), 2),
            ]);
        });

        $this->adiarChavesEstrangeirasNoSqlite();

        Schema::table('lotes', function (Blueprint $table) {
            $table->unsignedInteger('qtd_animais')->nullable(false)->change();
            $table->decimal('custo_aquisicao', 14, 2)->nullable(false)->change();
        });

        Schema::table('lotes', function (Blueprint $table) {
            $table->dropColumn(['nome', 'desfeito_em']);
        });

        Schema::table('venda_animal', function (Blueprint $table) {
            $table->dropColumn('custo_era_media_do_lote');
        });
    }

    // O SQLite refaz a tabela inteira num change() (cria, copia, apaga, renomeia); com
    // animais apontando para lotes, a chave estrangeira só pode ser conferida no fim
    // da transação. No MySQL o change() é um ALTER e isto não se aplica.
    private function adiarChavesEstrangeirasNoSqlite(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
    }

    private function daCustoAosAnimaisDoLote(object $lote): void
    {
        $semCusto = DB::table('animais')->where('lote_id', $lote->id)->whereNull('custo_aquisicao')->orderBy('id')->get(['id', 'status']);
        if ($semCusto->isEmpty()) {
            return;
        }

        $qtd = (int) $lote->qtd_animais;
        $total = round((float) $lote->custo_aquisicao, 2);
        $unitario = $qtd > 0 ? round($total / $qtd, 2) : 0.0;

        $ativos = $semCusto->where('status', 'ativo')->values();
        $ativosDoLote = DB::table('animais')->where('lote_id', $lote->id)->where('status', 'ativo')->count();
        // A soma dos ativos bate com o custo do lote (o número que a venda usaria
        // hoje) quando o número de ativos bate com qtd_animais e nenhum já tinha custo.
        $acertaCentavos = $ativosDoLote === $qtd && $ativos->count() === $qtd;
        if ($qtd <= 0) {
            Log::warning("Lote {$lote->id}: qtd_animais {$qtd}; ativo, morto e transferido sem custo ficam com 0,00 e o vendido recebe o custo gravado na venda.");
        } elseif ($ativosDoLote !== $qtd) {
            Log::warning("Lote {$lote->id}: {$ativosDoLote} animais ativos para qtd_animais {$qtd}; cada um recebe o custo dividido por {$qtd}, sem acerto de centavos.");
        }

        foreach ($semCusto as $animal) {
            $custo = $unitario;
            if ($animal->status === 'ativo' && $acertaCentavos && $animal->id === $ativos->last()->id) {
                $custo = round($total - $unitario * ($qtd - 1), 2);
            } elseif ($animal->status === 'vendido') {
                $gravado = $this->custoGravadoNaVendaAtual($animal->id);
                $custo = $gravado ?? $unitario;
            }
            DB::table('animais')->where('id', $animal->id)->update(['custo_aquisicao' => $custo]);
        }
    }

    /** Custo gravado na versão atual (a não substituída) da venda do animal. */
    private function custoGravadoNaVendaAtual(int $animalId): ?float
    {
        $custo = DB::table('venda_animal')
            ->join('vendas', 'vendas.id', '=', 'venda_animal.venda_id')
            ->where('venda_animal.animal_id', $animalId)
            ->whereNotNull('venda_animal.custo')
            ->whereNotIn('vendas.id', DB::table('vendas')->whereNotNull('venda_original_id')->select('venda_original_id'))
            ->orderByDesc('vendas.id')
            ->value('venda_animal.custo');

        return $custo === null ? null : round((float) $custo, 2);
    }
};
