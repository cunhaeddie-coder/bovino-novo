<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// DAr13 (08/12/2026), o fuso por fazenda: `fazendas.fuso`, o horário do estado (INV-071).
// Só acrescenta. A tabela abaixo é a das 27 UF congelada na migração: ela não chama o
// HorarioDaFazenda, que pode mudar depois. O Amazonas tem dois horários e a escolha não se
// adivinha, então o up() para se houver fazenda nele (ou em estado fora da tabela).
return new class extends Migration
{
    private const TABELA = [
        'AC' => 'America/Rio_Branco',
        'AL' => 'America/Maceio',
        'AP' => 'America/Belem',
        'BA' => 'America/Bahia',
        'CE' => 'America/Fortaleza',
        'DF' => 'America/Sao_Paulo',
        'ES' => 'America/Sao_Paulo',
        'GO' => 'America/Sao_Paulo',
        'MA' => 'America/Fortaleza',
        'MG' => 'America/Sao_Paulo',
        'MS' => 'America/Campo_Grande',
        'MT' => 'America/Cuiaba',
        'PA' => 'America/Belem',
        'PB' => 'America/Fortaleza',
        'PE' => 'America/Recife',
        'PI' => 'America/Fortaleza',
        'PR' => 'America/Sao_Paulo',
        'RJ' => 'America/Sao_Paulo',
        'RN' => 'America/Fortaleza',
        'RO' => 'America/Porto_Velho',
        'RR' => 'America/Boa_Vista',
        'RS' => 'America/Sao_Paulo',
        'SC' => 'America/Sao_Paulo',
        'SE' => 'America/Maceio',
        'SP' => 'America/Sao_Paulo',
        'TO' => 'America/Araguaina',
    ];

    public function up(): void
    {
        $this->conferirOsEstados();

        Schema::table('fazendas', function (Blueprint $table) {
            $table->string('fuso', 40)->default('America/Sao_Paulo')->after('estado');
        });

        $quando = '';
        $horarios = [];
        foreach (self::TABELA as $uf => $fuso) {
            $quando .= ' WHEN ? THEN ?';
            $horarios[] = $uf;
            $horarios[] = $fuso;
        }
        DB::update("UPDATE fazendas SET fuso = CASE estado{$quando} END WHERE estado IS NOT NULL", $horarios);
    }

    public function down(): void
    {
        Schema::table('fazendas', function (Blueprint $table) {
            $table->dropColumn('fuso');
        });
    }

    private function conferirOsEstados(): void
    {
        $fora = DB::table('fazendas')
            ->whereNotNull('estado')
            ->whereNotIn('estado', array_keys(self::TABELA))
            ->orderBy('id')
            ->first(['id', 'estado']);

        if ($fora !== null) {
            throw new RuntimeException("A fazenda {$fora->id} tem o estado {$fora->estado}: informe o horário dela antes de migrar.");
        }
    }
};
