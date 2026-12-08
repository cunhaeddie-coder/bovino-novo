<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * DAr13: a leitura do horário da fazenda (`HojeDaFazenda::de($id)`, a consulta `select "fuso"
 * from "fazendas"`) é leitura comum e fica sempre ANTES do `DB::transaction`: dentro dela, antes
 * da última trava, fixaria a foto do REPEATABLE READ (o defeito do D3 do spike). Quem usa este
 * apoio falha ao fim de cada teste se alguma ação tiver lido o horário dentro de uma transação.
 *
 * O teste roda dentro da transação do `RefreshDatabase` (nível 1): só conta o que passa do nível 1.
 */
trait VigiaOHorarioForaDaTransacao
{
    /** @var array<int, string> o SQL de cada leitura do horário feita dentro de uma transação */
    protected array $leiturasDoHorarioNaTransacao = [];

    protected function setUpVigiaOHorarioForaDaTransacao(): void
    {
        DB::listen(function ($consulta) {
            if (str_contains(strtolower($consulta->sql), 'select "fuso" from "fazendas"') && DB::transactionLevel() > 1) {
                $this->leiturasDoHorarioNaTransacao[] = $consulta->sql;
            }
        });
    }

    protected function tearDownVigiaOHorarioForaDaTransacao(): void
    {
        Assert::assertSame([], $this->leiturasDoHorarioNaTransacao, 'o horário da fazenda foi lido dentro de uma transação (DAr13)');
    }
}
