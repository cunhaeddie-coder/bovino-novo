<?php

namespace Tests\Unit;

use App\Support\DivisaoIgual;
use DomainException;
use PHPUnit\Framework\TestCase;

class DivisaoIgualTest extends TestCase
{
    public function test_dez_mil_por_tres_deixa_os_centavos_no_ultimo(): void
    {
        $this->assertSame([3333.33, 3333.33, 3333.34], DivisaoIgual::dividir(10000.00, 3));
    }

    public function test_total_que_divide_exato_nao_tem_resto(): void
    {
        $this->assertSame([2350.0, 2350.0], DivisaoIgual::dividir('4700.00', 2));
    }

    public function test_um_animal_leva_o_total(): void
    {
        $this->assertSame([777.77], DivisaoIgual::dividir(777.77, 1));
    }

    public function test_base_arredondada_para_o_centavo_mais_proximo_como_o_marketplace_fazia(): void
    {
        // 1,00 / 6 = 0,1666...: base 0,17 nos cinco primeiros, o ultimo leva 0,15.
        $this->assertSame([0.17, 0.17, 0.17, 0.17, 0.17, 0.15], DivisaoIgual::dividir(1.00, 6));
    }

    public function test_centavos_em_inteiro_somam_o_total(): void
    {
        $valores = DivisaoIgual::dividirCentavos(1000001, 7);
        $this->assertCount(7, $valores);
        $this->assertSame(1000001, array_sum($valores));
    }

    public function test_dois_centavos_por_tres_e_recusado(): void
    {
        $this->expectException(DomainException::class);
        DivisaoIgual::dividir(0.02, 3);
    }

    public function test_divisao_que_deixa_o_ultimo_com_valor_negativo_e_recusada(): void
    {
        // 0,10 / 7: base 0,01; ultimo = 0,04 -> valido.
        $this->assertSame(10, array_sum(DivisaoIgual::dividirCentavos(10, 7)));
        // 0,05 / 8: base 0,01; ultimo = 0,05 - 0,07 < 0.
        $this->expectException(DomainException::class);
        DivisaoIgual::dividir(0.05, 8);
    }

    public function test_quantidade_menor_que_um_e_recusada(): void
    {
        $this->expectException(DomainException::class);
        DivisaoIgual::dividir(100.00, 0);
    }
}
