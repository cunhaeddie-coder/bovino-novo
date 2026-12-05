<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 2, itens 6 e 7 (DAp3, migração D): o piquete completo, o lugar de cada
// animal e o movimento da pastagem, com a carga das trocas antigas.
//  - piquetes ganha tamanho, tipo, capacidade, situação à mão, observação e
//    arquivado_em; dias_descanso passa a aceitar vazio;
//  - animais ganha piquete_id (o lugar atual, como o lote_id);
//  - tabelas novas: piquete_historico e os três níveis do movimento;
//  - a carga: cada troca de trocas_piquete que ainda não virou movimento vira um
//    (trocas_piquete fica, só leitura). Roda numa transação e leva só as pendentes.
// Cada passo confere antes de criar: no MySQL a estrutura não volta com a
// transação, e um 2º up() não pode dar "Duplicate column".
return new class extends Migration
{
    public function up(): void
    {
        $this->adiarChavesEstrangeirasNoSqlite();

        if (Schema::hasColumn('piquetes', 'dias_descanso')) {
            Schema::table('piquetes', function (Blueprint $table) {
                $table->unsignedInteger('dias_descanso')->nullable()->change();
            });
        }

        Schema::table('piquetes', function (Blueprint $table) {
            if (! Schema::hasColumn('piquetes', 'tamanho')) {
                $table->decimal('tamanho', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'tamanho_unidade')) {
                $table->string('tamanho_unidade', 20)->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'tamanho_hectares_por_unidade')) {
                $table->decimal('tamanho_hectares_por_unidade', 8, 4)->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'tamanho_unidade_nome')) {
                $table->string('tamanho_unidade_nome', 40)->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'tipo_pastagem_id')) {
                $table->foreignId('tipo_pastagem_id')->nullable()->constrained('tipos_pastagem');
            } elseif (! $this->temChave('piquetes', 'tipo_pastagem_id')) {
                $table->foreign('tipo_pastagem_id')->references('id')->on('tipos_pastagem');
            }
            if (! Schema::hasColumn('piquetes', 'capacidade_media')) {
                $table->unsignedInteger('capacidade_media')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'capacidade_aguas')) {
                $table->unsignedInteger('capacidade_aguas')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'capacidade_seca')) {
                $table->unsignedInteger('capacidade_seca')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'dias_uso')) {
                $table->unsignedInteger('dias_uso')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'situacao_manual')) {
                $table->string('situacao_manual', 10)->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'situacao_manual_desde')) {
                $table->date('situacao_manual_desde')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'observacao')) {
                $table->text('observacao')->nullable();
            }
            if (! Schema::hasColumn('piquetes', 'arquivado_em')) {
                $table->timestamp('arquivado_em')->nullable();
            }
            if (! Schema::hasIndex('piquetes', ['fazenda_id', 'arquivado_em'])) {
                $table->index(['fazenda_id', 'arquivado_em']);
            }
        });

        Schema::table('animais', function (Blueprint $table) {
            if (! Schema::hasColumn('animais', 'piquete_id')) {
                $table->foreignId('piquete_id')->nullable()->constrained('piquetes');
            } elseif (! $this->temChave('animais', 'piquete_id')) {
                $table->foreign('piquete_id')->references('id')->on('piquetes');
            }
            if (! Schema::hasIndex('animais', ['fazenda_id', 'piquete_id'])) {
                $table->index(['fazenda_id', 'piquete_id']);
            }
        });

        $this->recriarAsTabelasPelaMetade();

        if (! Schema::hasTable('piquete_historico')) {
            Schema::create('piquete_historico', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->constrained('fazendas');
                // A linha do piquete excluído fica, com o nome nos dados.
                $table->foreignId('piquete_id')->nullable()->constrained('piquetes')->nullOnDelete();
                $table->foreignId('usuario_id')->constrained('usuarios');
                $table->string('tipo', 20);
                $table->json('alteracoes');
                $table->string('chave_idempotencia');
                $table->timestamp('created_at')->nullable();

                $table->unique(['fazenda_id', 'chave_idempotencia']);
                $table->index(['piquete_id', 'id']);
            });
        }

        if (! Schema::hasTable('movimentos_pastagem')) {
            Schema::create('movimentos_pastagem', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fazenda_id')->constrained('fazendas');
                // Só a carga das trocas fica sem pessoa: "autor não registrado".
                $table->foreignId('usuario_id')->nullable()->constrained('usuarios');
                $table->date('data');
                $table->foreignId('lote_id')->nullable()->constrained('lotes');
                $table->foreignId('troca_piquete_id')->nullable()->unique()->constrained('trocas_piquete');
                $table->string('carga', 20)->nullable();
                $table->timestamp('desfeito_em')->nullable();
                $table->foreignId('desfeito_por')->nullable()->constrained('usuarios');
                $table->string('chave_idempotencia');
                $table->timestamps();

                $table->unique(['fazenda_id', 'chave_idempotencia']);
                $table->index(['fazenda_id', 'data']);
            });
        }

        if (! Schema::hasTable('movimento_pastagem_destinos')) {
            Schema::create('movimento_pastagem_destinos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('movimento_id')->constrained('movimentos_pastagem');
                $table->foreignId('piquete_id')->constrained('piquetes');
                $table->string('descanso', 20);
                $table->unsignedInteger('dias_vazio')->nullable();
                $table->unsignedInteger('prazo_descanso')->nullable();

                $table->unique(['movimento_id', 'piquete_id']);
            });
        }

        if (! Schema::hasTable('movimento_pastagem_animais')) {
            Schema::create('movimento_pastagem_animais', function (Blueprint $table) {
                $table->id();
                $table->foreignId('movimento_id')->constrained('movimentos_pastagem');
                $table->foreignId('destino_id')->constrained('movimento_pastagem_destinos');
                $table->foreignId('animal_id')->constrained('animais');
                $table->foreignId('piquete_origem_id')->nullable()->constrained('piquetes');

                $table->unique(['movimento_id', 'animal_id']);
                $table->index(['animal_id', 'movimento_id']);
                $table->index(['piquete_origem_id']);
            });
        }

        DB::transaction(fn () => $this->carregarAsTrocas());
    }

    // A ordem: as tabelas que apontam para outras saem primeiro; depois a
    // chave estrangeira antes do índice e da coluna (MySQL 1553). O
    // dias_descanso continua anulável: o down não inventa prazo, e o código de
    // antes aceita o nulo na conta. A carga se desfaz junto com as tabelas.
    public function down(): void
    {
        $this->adiarChavesEstrangeirasNoSqlite();

        Schema::dropIfExists('movimento_pastagem_animais');
        Schema::dropIfExists('movimento_pastagem_destinos');
        Schema::dropIfExists('movimentos_pastagem');
        Schema::dropIfExists('piquete_historico');

        if (Schema::hasColumn('animais', 'piquete_id')) {
            Schema::table('animais', function (Blueprint $table) {
                if ($this->temChave('animais', 'piquete_id')) {
                    $table->dropForeign(['piquete_id']);
                }
                if (Schema::hasIndex('animais', ['fazenda_id', 'piquete_id'])) {
                    $table->dropIndex(['fazenda_id', 'piquete_id']);
                }
                $table->dropColumn('piquete_id');
            });
        }

        Schema::table('piquetes', function (Blueprint $table) {
            if (Schema::hasColumn('piquetes', 'tipo_pastagem_id') && $this->temChave('piquetes', 'tipo_pastagem_id')) {
                $table->dropForeign(['tipo_pastagem_id']);
            }
            if (Schema::hasIndex('piquetes', ['fazenda_id', 'arquivado_em'])) {
                $table->dropIndex(['fazenda_id', 'arquivado_em']);
            }
        });

        $colunas = array_values(array_filter([
            'tamanho', 'tamanho_unidade', 'tamanho_hectares_por_unidade', 'tamanho_unidade_nome', 'tipo_pastagem_id',
            'capacidade_media', 'capacidade_aguas', 'capacidade_seca', 'dias_uso',
            'situacao_manual', 'situacao_manual_desde', 'observacao', 'arquivado_em',
        ], fn (string $coluna) => Schema::hasColumn('piquetes', $coluna)));
        if ($colunas !== []) {
            Schema::table('piquetes', fn (Blueprint $table) => $table->dropColumn($colunas));
        }
    }

    /** A chave estrangeira da coluna existe? */
    private function temChave(string $tabela, string $coluna): bool
    {
        foreach (Schema::getForeignKeys($tabela) as $chave) {
            if ($chave['columns'] === [$coluna]) {
                return true;
            }
        }

        return false;
    }

    /** A tabela existe com todas as chaves estrangeiras e a única do código? */
    private function tabelaCompleta(string $tabela, int $chaves, array $unica): bool
    {
        if (count(Schema::getForeignKeys($tabela)) !== $chaves) {
            return false;
        }
        foreach (Schema::getIndexes($tabela) as $indice) {
            if ($indice['unique'] && $indice['columns'] === $unica) {
                return true;
            }
        }

        return false;
    }

    /**
     * A subida que parou no meio deixa uma tabela nova sem as chaves e sem a
     * única. Com todas vazias, as incompletas saem (as filhas primeiro) e o
     * resto da subida as cria de novo; com linha, a subida para sem apagar nada.
     */
    private function recriarAsTabelasPelaMetade(): void
    {
        // Da filha para a mãe: [tabela, chaves estrangeiras, única].
        $tabelas = [
            ['movimento_pastagem_animais', 4, ['movimento_id', 'animal_id']],
            ['movimento_pastagem_destinos', 2, ['movimento_id', 'piquete_id']],
            ['movimentos_pastagem', 5, ['fazenda_id', 'chave_idempotencia']],
            ['piquete_historico', 3, ['fazenda_id', 'chave_idempotencia']],
        ];

        $existentes = array_values(array_filter($tabelas, fn (array $t) => Schema::hasTable($t[0])));
        $incompleta = false;
        foreach ($existentes as [$tabela, $chaves, $unica]) {
            $incompleta = $incompleta || ! $this->tabelaCompleta($tabela, $chaves, $unica);
        }
        if (! $incompleta) {
            return;
        }

        foreach ($existentes as [$tabela]) {
            if (DB::table($tabela)->exists()) {
                throw new RuntimeException('A migração D ficou pela metade com dados: confira à mão.');
            }
        }
        foreach ($existentes as [$tabela]) {
            Schema::drop($tabela);
        }
    }

    // O SQLite refaz a tabela inteira num change() ou no drop de chave
    // estrangeira; com outras tabelas apontando para ela, a conferência fica
    // para o fim da transação. No MySQL isto não se aplica.
    private function adiarChavesEstrangeirasNoSqlite(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
    }

    /** Cada troca que ainda não virou movimento, por data e id (DAp3). */
    private function carregarAsTrocas(): void
    {
        $trocas = DB::table('trocas_piquete')
            ->whereNotIn('id', DB::table('movimentos_pastagem')->whereNotNull('troca_piquete_id')->select('troca_piquete_id'))
            ->orderBy('data_troca')
            ->orderBy('id')
            ->get();

        foreach ($trocas as $troca) {
            $dia = substr((string) $troca->data_troca, 0, 10);
            [$animais, $carga] = $this->animaisDaTroca($troca, $dia);

            $movimentoId = DB::table('movimentos_pastagem')->insertGetId([
                'fazenda_id' => $troca->fazenda_id,
                'usuario_id' => null,
                'data' => $dia,
                'lote_id' => $troca->lote_id,
                'troca_piquete_id' => $troca->id,
                'carga' => $carga,
                'chave_idempotencia' => 'troca:'.$troca->id,
                'created_at' => $troca->created_at,
                'updated_at' => $troca->updated_at,
            ]);

            $destinoId = DB::table('movimento_pastagem_destinos')->insertGetId([
                'movimento_id' => $movimentoId,
                'piquete_id' => $troca->piquete_destino_id,
                'descanso' => $this->descansoDaTroca($troca),
                'dias_vazio' => null,
                'prazo_descanso' => null,
            ]);

            foreach (array_chunk($animais, 200) as $parte) {
                DB::table('movimento_pastagem_animais')->insert(array_map(fn (int $animalId) => [
                    'movimento_id' => $movimentoId,
                    'destino_id' => $destinoId,
                    'animal_id' => $animalId,
                    'piquete_origem_id' => $troca->piquete_origem_id,
                ], $parte));
                // Em ordem de data, o último movimento de cada animal fica o lugar dele.
                DB::table('animais')->whereIn('id', $parte)->update(['piquete_id' => $troca->piquete_destino_id]);
            }
        }
    }

    private function descansoDaTroca(object $troca): string
    {
        if ($troca->descanso_interrompido) {
            return 'interrompido';
        }

        $saidaAnterior = DB::table('trocas_piquete')
            ->where('piquete_origem_id', $troca->piquete_destino_id)
            ->where(function ($q) use ($troca) {
                $q->where('data_troca', '<', $troca->data_troca)
                    ->orWhere(fn ($q2) => $q2->where('data_troca', $troca->data_troca)->where('id', '<', $troca->id));
            })
            ->exists();

        return $saidaAnterior ? 'cumprido' : 'primeira_entrada';
    }

    /**
     * Os animais do lote no dia da troca, pelo histórico do lote lido até o fim
     * do dia; sem nenhuma linha até lá, os do lote hoje. Fica fora quem saiu da
     * fazenda antes do dia da troca.
     *
     * @return array{0: array<int,int>, 1: string}
     */
    private function animaisDaTroca(object $troca, string $dia): array
    {
        $ate = Carbon::parse($dia)->addDay()->toDateString();
        $linhas = DB::table('lote_historico')
            ->where('lote_id', $troca->lote_id)
            ->where('created_at', '<', $ate)
            ->orderBy('id')
            ->get(['tipo', 'animal_ids']);

        if ($linhas->isEmpty()) {
            $ids = DB::table('animais')->where('lote_id', $troca->lote_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $carga = 'pelo_lote_atual';
        } else {
            $no = [];
            foreach ($linhas as $linha) {
                $lista = json_decode((string) $linha->animal_ids, true) ?: [];
                foreach ($lista as $id) {
                    if (in_array($linha->tipo, ['criado', 'colocados'], true)) {
                        $no[(int) $id] = true;
                    } else {
                        unset($no[(int) $id]);
                    }
                }
            }
            $ids = array_keys($no);
            $carga = 'pelo_historico';
        }

        if ($ids === []) {
            return [[], $carga];
        }

        $presentes = [];
        foreach (array_chunk($ids, 500) as $parte) {
            $presentes = array_merge($presentes, DB::table('animais')
                ->whereIn('id', $parte)
                ->where(fn ($q) => $q->whereNull('data_saida')->orWhere('data_saida', '>=', $dia))
                ->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        sort($presentes);

        return [$presentes, $carga];
    }
};
