<?php

namespace Tests\Feature\Migracoes;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// O MySQL recusa nome de índice com mais de 64 caracteres; o SQLite não tem
// limite e a suíte não pegaria. Este teste guarda o limite do MySQL.
class NomesDosIndicesTest extends TestCase
{
    use RefreshDatabase;

    private const LIMITE_MYSQL = 64;

    public function test_nenhum_indice_passa_do_limite_de_nome_do_mysql(): void
    {
        $indices = DB::select(
            "select name, tbl_name from sqlite_master where type = 'index' and name not like 'sqlite_%'"
        );

        $longos = [];
        foreach ($indices as $indice) {
            if (strlen($indice->name) > self::LIMITE_MYSQL) {
                $longos[] = $indice->name.' ('.strlen($indice->name).' caracteres, tabela '.$indice->tbl_name.')';
            }
        }

        $this->assertSame(
            [],
            $longos,
            "Índices com nome maior que 64 caracteres (o MySQL recusa):\n".implode("\n", $longos)
        );
    }
}
