<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Etapa 4, pacote 1 (DE6, DE14): `animais.data_entrada`, o dia em que o animal entrou no
// rebanho (INV-072). Nula para o que não tem de onde tirar (o patrimônio inicial): sem
// limite (FD2). A migração preenche só o que já está gravado:
//  - comprado: o dia da compra (`compras.data_compra`, hora de parede, DAr11), na versão
//    mais recente da compra que tem o animal;
//  - nascido: o dia do nascimento (`nascimentos.data_nascimento`, hora de parede);
//  - transferido para cá: o dia do instante da transferência, no horário da fazenda de
//    DESTINO (DAr13, "cada lado usa o horário dele"; é o `diaDe()` dela, o mesmo dia que o
//    `TransferenciaFazendaService` grava daqui em diante), com o fuso congelado de `fazendas.fuso`.
// O down() PARA, sem apagar nada, se houver animal `desfeito` (status que só existe com a
// coluna: o estado não cabe sem ela).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('animais', function (Blueprint $table) {
            $table->date('data_entrada')->nullable();
        });

        // Compra: a versão mais recente (maior id) que tem o animal.
        $compras = DB::table('compra_itens')
            ->join('compras', 'compras.id', '=', 'compra_itens.compra_id')
            ->orderBy('compra_itens.compra_id')
            ->get(['compra_itens.animal_id', 'compras.data_compra']);
        foreach ($compras as $linha) {
            DB::table('animais')->where('id', $linha->animal_id)->update(['data_entrada' => substr((string) $linha->data_compra, 0, 10)]);
        }

        foreach (DB::table('nascimentos')->orderBy('id')->get(['animal_ids', 'data_nascimento']) as $nascimento) {
            $ids = json_decode((string) $nascimento->animal_ids, true) ?: [];
            if ($ids !== []) {
                DB::table('animais')->whereIn('id', $ids)->update(['data_entrada' => substr((string) $nascimento->data_nascimento, 0, 10)]);
            }
        }

        $transferencias = DB::table('transferencia_animal')
            ->join('transferencias_fazenda', 'transferencias_fazenda.id', '=', 'transferencia_animal.transferencia_id')
            ->join('fazendas', 'fazendas.id', '=', 'transferencias_fazenda.fazenda_destino_id')
            ->get(['transferencia_animal.animal_destino_id', 'transferencias_fazenda.data_transferencia', 'fazendas.fuso']);
        foreach ($transferencias as $linha) {
            $dia = Carbon::parse($linha->data_transferencia, 'UTC')->setTimezone($linha->fuso ?: 'America/Sao_Paulo')->format('Y-m-d');
            DB::table('animais')->where('id', $linha->animal_destino_id)->update(['data_entrada' => $dia]);
        }
    }

    public function down(): void
    {
        $desfeitos = DB::table('animais')->where('status', 'desfeito')->count();
        if ($desfeitos > 0) {
            throw new RuntimeException("Não dá para descer: {$desfeitos} animal(is) com a entrada desfeita (status desfeito), e esse estado não cabe sem a coluna data_entrada. Nada foi apagado.");
        }

        Schema::table('animais', function (Blueprint $table) {
            $table->dropColumn('data_entrada');
        });
    }
};
