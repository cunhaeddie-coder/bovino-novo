<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 3 / DA2 (07/12/2026), migração 1 — e-mail da conta e histórico.
// Só acrescenta: coluna nova em usuarios, duas tabelas novas e os e-mails
// que já existem passam para minúsculas e sem espaço nas pontas.
return new class extends Migration
{
    public function up(): void
    {
        $this->conferirQueNaoHaEmailRepetido();

        Schema::table('usuarios', function (Blueprint $table) {
            $table->timestamp('email_confirmado_em')->nullable();
        });

        // A conferência acima já garantiu que a normalização não cria e-mail repetido.
        DB::table('usuarios')->whereNotNull('email')->update(['email' => DB::raw('LOWER(TRIM(email))')]);

        Schema::create('links_da_conta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->string('finalidade', 20);
            $table->string('email_destino');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expira_em');
            $table->timestamp('usado_em')->nullable();
            $table->timestamp('invalidado_em')->nullable();
            $table->timestamps();

            $table->index(['usuario_id', 'finalidade']);
        });

        Schema::create('eventos_conta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->foreignId('autor_id')->nullable()->constrained('usuarios');
            $table->string('tipo', 40);
            $table->json('dados')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['usuario_id', 'id']);
        });
    }

    // A collation _ci cobre as maiúsculas, mas não o espaço nas pontas: "ana@x.com"
    // e "ana@x.com " convivem hoje e viram o mesmo e-mail ao normalizar. Antes de
    // mudar qualquer coisa, confere; se houver, para sem mexer em nada (como a
    // migração D da Pastagem).
    private function conferirQueNaoHaEmailRepetido(): void
    {
        $grupos = [];
        foreach (DB::table('usuarios')->whereNotNull('email')->pluck('email') as $email) {
            $grupos[mb_strtolower(trim($email))][] = $email;
        }

        $repetidos = array_keys(array_filter($grupos, fn (array $emails) => count($emails) > 1));
        if ($repetidos !== []) {
            throw new RuntimeException(
                'A migração de e-mail da conta parou sem mudar nada: estes e-mails, escritos de outro jeito '
                .'(maiúsculas ou espaço nas pontas), viram o mesmo e-mail: '.implode(', ', $repetidos)
                .'. Acerte as contas repetidas à mão e rode de novo.'
            );
        }
    }

    public function down(): void
    {
        // As minúsculas NÃO são desfeitas: o e-mail de antes não é recuperável
        // (e a forma em minúsculas é a correta). Descer só tira o que subiu.
        Schema::dropIfExists('eventos_conta');
        Schema::dropIfExists('links_da_conta');

        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('email_confirmado_em');
        });
    }
};
