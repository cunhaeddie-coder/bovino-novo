<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 5, pacote 2 (DQ18, a forma C): "tantos animais no lugar de tantos adultos". A conta usa cabecas / animais.
// `conta_bezerro` e `conta_jovem` ficam, como derivados. A migração converte o decimal de hoje: as seis escolhas a um toque
// e, para qualquer outro, 100 animais e o valor x 100 em cabeças, reduzidos pelo máximo divisor comum. Nulo continua nulo.
// O down() só tira as quatro colunas: o decimal não é tocado em nenhum dos dois sentidos.
return new class extends Migration
{
    /** centésimos => [animais, cabeças] */
    private const A_UM_TOQUE = [100 => [1, 1], 75 => [4, 3], 67 => [3, 2], 50 => [2, 1], 33 => [3, 1], 25 => [4, 1]];

    private const CATEGORIAS = ['bezerro', 'jovem'];

    public function up(): void
    {
        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            foreach (self::CATEGORIAS as $categoria) {
                $table->unsignedTinyInteger("conta_{$categoria}_animais")->nullable();
                $table->unsignedTinyInteger("conta_{$categoria}_cabecas")->nullable();
            }
        });

        foreach (DB::table('configuracoes_fazenda')->orderBy('id')->get(['id', 'conta_bezerro', 'conta_jovem']) as $linha) {
            $novos = [];
            foreach (self::CATEGORIAS as $categoria) {
                $decimal = $linha->{"conta_{$categoria}"};
                if ($decimal === null) {
                    continue;
                }
                [$novos["conta_{$categoria}_animais"], $novos["conta_{$categoria}_cabecas"]] = $this->proporcao((int) round((float) $decimal * 100));
            }
            if ($novos !== []) {
                DB::table('configuracoes_fazenda')->where('id', $linha->id)->update($novos);
            }
        }
    }

    public function down(): void
    {
        Schema::table('configuracoes_fazenda', function (Blueprint $table) {
            foreach (self::CATEGORIAS as $categoria) {
                $table->dropColumn(["conta_{$categoria}_animais", "conta_{$categoria}_cabecas"]);
            }
        });
    }

    /** @return array{int, int} */
    private function proporcao(int $centesimos): array
    {
        if (isset(self::A_UM_TOQUE[$centesimos])) {
            return self::A_UM_TOQUE[$centesimos];
        }
        [$a, $b] = [100, $centesimos];
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return [intdiv(100, $a), intdiv($centesimos, $a)];
    }
};
