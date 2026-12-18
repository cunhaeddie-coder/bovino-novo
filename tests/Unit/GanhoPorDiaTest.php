<?php

namespace Tests\Unit;

use App\Support\Rebanho\GanhoPorDia;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 4, pacote 4 (LP9): o ganho por dia, uma regra num lugar só. Escrito antes do código (E4-A4.01).
 *
 * Contrato escolhido (a E4-A4.04 segue): `GanhoPorDia::calcular(array $atual, ?array $anterior): array`, em que cada pesagem é
 * `['peso' => float, 'dia' => 'AAAA-MM-DD', 'media' => bool]` e o anterior é nulo quando o animal não tem pesagem de dia anterior.
 * Devolve `['ganho' => ?float, 'ganho_media' => bool]`: `(peso - peso anterior) / dias entre os dois`, com 2 casas; nulo sem
 * anterior e quando o anterior não é de um dia antes; `ganho_media` é verdadeiro quando uma das duas pesagens é média (INV-021).
 * O site repete a conta só na tela do curral (`lib/pesagem.ts`), com os mesmos casos.
 */
class GanhoPorDiaTest extends TestCase
{
    private function p(float $peso, string $dia, bool $media = false): array
    {
        return ['peso' => $peso, 'dia' => $dia, 'media' => $media];
    }

    public function test_o_ganho_e_a_diferenca_dividida_pelos_dias_com_duas_casas(): void
    {
        $r = GanhoPorDia::calcular($this->p(372.40, '2026-12-10'), $this->p(349.15, '2026-11-22'));

        $this->assertSame(1.29, $r['ganho'], '(372,40 - 349,15) / 18 = 1,2916...');
        $this->assertFalse($r['ganho_media']);
    }

    public function test_o_arredondamento_e_o_da_segunda_casa(): void
    {
        $this->assertSame(0.67, GanhoPorDia::calcular($this->p(302.0, '2026-12-04'), $this->p(300.0, '2026-12-01'))['ganho'], '2 / 3 = 0,666...');
        $this->assertSame(3.05, GanhoPorDia::calcular($this->p(330.5, '2026-12-11'), $this->p(300.0, '2026-12-01'))['ganho']);
    }

    public function test_quem_perdeu_peso_tem_ganho_negativo(): void
    {
        $this->assertSame(-0.4, GanhoPorDia::calcular($this->p(296.0, '2026-12-11'), $this->p(300.0, '2026-12-01'))['ganho']);
    }

    public function test_sem_anterior_o_ganho_e_nulo(): void
    {
        $r = GanhoPorDia::calcular($this->p(300.0, '2026-12-01'), null);

        $this->assertNull($r['ganho']);
        $this->assertFalse($r['ganho_media']);
    }

    public function test_o_anterior_do_mesmo_dia_ou_de_depois_nao_conta(): void
    {
        $this->assertNull(GanhoPorDia::calcular($this->p(310.0, '2026-12-05'), $this->p(300.0, '2026-12-05'))['ganho']);
        $this->assertNull(GanhoPorDia::calcular($this->p(310.0, '2026-12-05'), $this->p(300.0, '2026-12-06'))['ganho']);
    }

    public function test_a_marca_de_media_vale_se_uma_das_duas_for_media(): void
    {
        $this->assertTrue(GanhoPorDia::calcular($this->p(331.0, '2026-12-11', true), $this->p(300.0, '2026-12-01'))['ganho_media']);
        $this->assertTrue(GanhoPorDia::calcular($this->p(331.0, '2026-12-11'), $this->p(300.0, '2026-12-01', true))['ganho_media']);
        $this->assertTrue(GanhoPorDia::calcular($this->p(331.0, '2026-12-11', true), $this->p(300.0, '2026-12-01', true))['ganho_media']);
        $this->assertFalse(GanhoPorDia::calcular($this->p(331.0, '2026-12-11'), $this->p(300.0, '2026-12-01'))['ganho_media']);
        $this->assertSame(3.1, GanhoPorDia::calcular($this->p(331.0, '2026-12-11', true), $this->p(300.0, '2026-12-01'))['ganho']);
    }

    public function test_a_virada_de_mes_e_de_ano_conta_os_dias_corridos(): void
    {
        $this->assertSame(1.5, GanhoPorDia::calcular($this->p(315.0, '2027-01-10'), $this->p(285.0, '2026-12-21'))['ganho'], '20 dias');
    }
}
