<?php

use App\Support\HorarioDaFazenda;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 4 (IM1, DQ10): o histórico da taxa da venda, só de inserir. A taxa que a fazenda já tinha no `responsavel_fiscal`
// é copiada, valendo do dia (na fazenda) em que foi gravada e com "quem paga" = vendedor. O `responsavel_fiscal` não muda.
// O down() PARA, sem apagar nada, quando há linha que o up() não recriaria a partir do `responsavel_fiscal`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxas_da_venda', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fazenda_id')->constrained('fazendas');
            $table->decimal('taxa', 6, 4);
            $table->date('vale_a_partir_de');
            $table->string('quem_paga_padrao', 10);
            $table->foreignId('usuario_id')->constrained('usuarios');
            $table->timestamp('created_at')->nullable();

            $table->index(['fazenda_id', 'vale_a_partir_de']);
        });

        $copias = $this->copias();
        if ($copias !== []) {
            DB::table('taxas_da_venda')->insert(array_values($copias));
        }
    }

    public function down(): void
    {
        $copias = $this->copias();
        $perdidas = 0;
        foreach (DB::table('taxas_da_venda')->orderBy('id')->get() as $linha) {
            $copia = $copias[$linha->fazenda_id] ?? null;
            if ($copia !== null && $this->igual((array) $linha, $copia)) {
                unset($copias[$linha->fazenda_id]);

                continue;
            }
            $perdidas++;
        }
        if ($perdidas > 0) {
            throw new RuntimeException("Não dá para descer: há {$perdidas} taxa(s) da venda gravada(s) no histórico que o responsavel_fiscal não guarda, e descer as apagaria. Nada foi apagado.");
        }

        Schema::dropIfExists('taxas_da_venda');
    }

    /** @return array<int, array<string, mixed>> fazenda => a linha do histórico que sai do `responsavel_fiscal` */
    private function copias(): array
    {
        $gravadas = DB::table('responsavel_fiscal')
            ->join('fazendas', 'fazendas.id', '=', 'responsavel_fiscal.fazenda_id')
            ->whereNotNull('responsavel_fiscal.taxa_venda_animal')
            ->orderBy('responsavel_fiscal.fazenda_id')
            ->get(['responsavel_fiscal.*', 'fazendas.fuso']);

        $copias = [];
        foreach ($gravadas as $gravada) {
            $instante = $gravada->updated_at ?? $gravada->created_at ?? now()->format('Y-m-d H:i:s');
            $copias[(int) $gravada->fazenda_id] = [
                'fazenda_id' => (int) $gravada->fazenda_id,
                'taxa' => number_format((float) $gravada->taxa_venda_animal, 4, '.', ''),
                'vale_a_partir_de' => Carbon::parse($instante, 'UTC')->setTimezone($gravada->fuso ?? HorarioDaFazenda::BRASILIA)->format('Y-m-d'),
                'quem_paga_padrao' => 'vendedor',
                'usuario_id' => (int) $gravada->usuario_id,
                'created_at' => $instante,
            ];
        }

        return $copias;
    }

    /**
     * @param  array<string, mixed>  $linha
     * @param  array<string, mixed>  $copia
     */
    private function igual(array $linha, array $copia): bool
    {
        return number_format((float) $linha['taxa'], 4, '.', '') === $copia['taxa']
            && substr((string) $linha['vale_a_partir_de'], 0, 10) === $copia['vale_a_partir_de']
            && $linha['quem_paga_padrao'] === $copia['quem_paga_padrao']
            && (int) $linha['usuario_id'] === $copia['usuario_id']
            && (string) $linha['created_at'] === (string) $copia['created_at'];
    }
};
