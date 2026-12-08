<?php

namespace Tests\Feature\Operacao;

use App\Support\HojeDaFazenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TresHorarios;
use Tests\Concerns\VigiaOHorarioForaDaTransacao;
use Tests\Feature\VerticalCompraInsumo\CompraDesfeitaNoDiaDaFazendaTest;
use Tests\Feature\VerticalPastagem\HorarioNaPastagemTest;
use Tests\TestCase;

/**
 * DAr13: o horário da fazenda se lê antes do `DB::transaction`, nunca dentro dele.
 *
 * O vigia (`VigiaOHorarioForaDaTransacao`) escuta as consultas e falha o teste que o usa se
 * `select "fuso" from "fazendas"` rodar numa transação. Ele está ligado nos testes que executam
 * cada ação que grava e tira um dia (os lugares 2, 5 a 8, 10, 12, 13 e 16 a 21 da DAr13):
 * `HorarioNasContasTest` (5 a 8), `HorarioNosNegociosTest` (16 a 21), `HorarioNaPastagemTest`
 * (10, 12 e 13) e `CompraDesfeitaNoDiaDaFazendaTest` (2). Na Pastagem, o `OrdemDasTravasTest` já
 * recusa também qualquer leitura comum antes da última trava.
 */
class HorarioForaDaTransacaoTest extends TestCase
{
    use RefreshDatabase;
    use TresHorarios;
    use VigiaOHorarioForaDaTransacao;

    public function test_o_controle_a_leitura_dentro_de_uma_transacao_e_anotada(): void
    {
        $f = $this->tresFazendas();

        DB::transaction(fn () => HojeDaFazenda::de($f['ms']->id));

        $this->assertCount(1, $this->leiturasDoHorarioNaTransacao);
        $this->leiturasDoHorarioNaTransacao = [];
    }

    public function test_a_leitura_antes_da_transacao_nao_e_anotada(): void
    {
        $f = $this->tresFazendas();

        $hoje = HojeDaFazenda::de($f['acre']->id);
        DB::transaction(fn () => $hoje->data());
        DB::transaction(fn () => HojeDaFazenda::de($f['goias'])->data());

        $this->assertSame([], $this->leiturasDoHorarioNaTransacao);
    }

    public function test_os_testes_de_cada_acao_usam_o_vigia(): void
    {
        foreach ([
            HorarioNasContasTest::class,
            HorarioNosNegociosTest::class,
            HorarioNaPastagemTest::class,
            CompraDesfeitaNoDiaDaFazendaTest::class,
        ] as $classe) {
            $this->assertContains(VigiaOHorarioForaDaTransacao::class, class_uses($classe), $classe);
        }
    }
}
