<?php

namespace Tests\Unit;

use App\Support\Arrendamento\PeriodoDoContrato as P;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PA4 (E4-A3.03): a conta de parcelas e de vencimentos do arrendamento, a tabela medida da seção 1
 * do plano, as bordas e as frases da FA1.
 */
class PeriodoDoContratoTest extends TestCase
{
    public static function tabelaMedida(): array
    {
        return [
            'mensal, ano inteiro' => ['2026-01-01', '2026-12-31', 'mensal', 12],
            'anual, dois anos' => ['2026-01-01', '2027-12-31', 'anual', 2],
            'mensal, de 15/01 a 14/01' => ['2026-01-15', '2027-01-14', 'mensal', 12],
            'mensal, de 31/01 a 30/04' => ['2026-01-31', '2026-04-30', 'mensal', 3],
            'mensal, de 01/03 a 31/08' => ['2026-03-01', '2026-08-31', 'mensal', 6],
            'mensal, fim igual ao início do ano seguinte' => ['2026-01-15', '2027-01-15', 'mensal', 12],
            'anual, de 29/02/2028' => ['2028-02-29', '2031-02-28', 'anual', 3],
            'mensal, de 31/01 a 28/02' => ['2026-01-31', '2026-02-28', 'mensal', 1],
            'mensal, 7 meses' => ['2026-05-10', '2026-12-09', 'mensal', 7],
        ];
    }

    #[DataProvider('tabelaMedida')]
    public function test_numero_de_parcelas_da_tabela_medida(string $ini, string $fim, string $per, int $esperado): void
    {
        $this->assertSame($esperado, P::numeroDeParcelas($ini, $fim, $per));
    }

    public function test_20_dias_nao_fecha_e_so_oferece_o_de_cima(): void
    {
        $this->recusa('Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 31/01/2026 (1 mês).',
            fn () => P::numeroDeParcelas('2026-01-01', '2026-01-20', 'mensal'));
    }

    public function test_frase_mensal_traz_as_duas_datas_mais_perto(): void
    {
        // De 01/03: 9 meses terminam em 30/11; 10 meses, em 31/12.
        $this->recusa('Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 30/11/2026 (9 meses) ou em 31/12/2026 (10 meses).',
            fn () => P::numeroDeParcelas('2026-03-01', '2026-12-15', 'mensal'));
    }

    public function test_frase_anual_traz_as_duas_datas_mais_perto(): void
    {
        $this->recusa('Com parcelas anuais, o contrato tem de fechar anos inteiros: termine em 31/12/2026 (1 ano) ou em 31/12/2027 (2 anos).',
            fn () => P::numeroDeParcelas('2026-01-01', '2027-06-30', 'anual'));
    }

    public function test_fim_igual_ou_antes_do_inicio(): void
    {
        $frase = 'O fim do contrato tem de ser depois do início.';
        $this->recusa($frase, fn () => P::numeroDeParcelas('2026-01-10', '2026-01-10', 'mensal'));
        $this->recusa($frase, fn () => P::numeroDeParcelas('2026-01-10', '2025-12-31', 'anual'));
    }

    public function test_120_parcelas_valem_e_121_nao(): void
    {
        $this->assertSame(120, P::numeroDeParcelas('2026-01-01', '2035-12-31', 'mensal'));
        $this->recusa('O contrato pode ter no máximo 120 parcelas.', fn () => P::numeroDeParcelas('2026-01-01', '2036-01-31', 'mensal'));
        $this->assertSame(120, P::numeroDeParcelas('2026-01-01', '2145-12-31', 'anual'));
        $this->recusa('O contrato pode ter no máximo 120 parcelas.', fn () => P::numeroDeParcelas('2026-01-01', '2146-12-31', 'anual'));
        $this->recusa('O contrato pode ter no máximo 120 parcelas.', fn () => P::numeroDeParcelas('2026-01-01', '2060-01-01', 'mensal'));
    }

    public function test_120_mais_um_pedaco_so_oferece_o_de_120(): void
    {
        $this->recusa('Com parcelas mensais, o contrato tem de fechar meses inteiros: termine em 31/12/2035 (120 meses).',
            fn () => P::numeroDeParcelas('2026-01-01', '2036-01-10', 'mensal'));
    }

    public function test_periodicidade_invalida(): void
    {
        $this->expectException(DomainException::class);
        P::numeroDeParcelas('2026-01-01', '2026-12-31', 'semanal');
    }

    public function test_primeiro_vencimento_padrao_sem_estouro(): void
    {
        $this->assertSame('2026-02-01', P::primeiroVencimentoPadrao('2026-01-01', 'mensal'));
        $this->assertSame('2026-02-28', P::primeiroVencimentoPadrao('2026-01-31', 'mensal'));
        $this->assertSame('2029-02-28', P::primeiroVencimentoPadrao('2028-02-29', 'anual'));
    }

    public function test_primeiro_vencimento_entre_o_inicio_e_um_periodo(): void
    {
        // No dia do início e no dia do início mais um período: os dois valem.
        P::conferirPrimeiroVencimento('2026-01-01', 'mensal', '2026-01-01');
        P::conferirPrimeiroVencimento('2026-01-01', 'mensal', '2026-02-01');
        P::conferirPrimeiroVencimento('2026-01-01', 'anual', '2027-01-01');
        $this->addToAssertionCount(3);

        $frase = 'O 1º vencimento tem de ficar entre 01/01/2026, o início do contrato, e 01/02/2026.';
        $this->recusa($frase, fn () => P::conferirPrimeiroVencimento('2026-01-01', 'mensal', '2025-12-31'));
        $this->recusa($frase, fn () => P::conferirPrimeiroVencimento('2026-01-01', 'mensal', '2026-02-02'));
        $this->recusa('O 1º vencimento tem de ficar entre 31/01/2026, o início do contrato, e 28/02/2026.',
            fn () => P::conferirPrimeiroVencimento('2026-01-31', 'mensal', '2026-03-01'));
    }

    public function test_vencimentos_mensais_a_partir_do_primeiro_vencimento(): void
    {
        $this->assertSame(
            ['2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10'],
            P::vencimentos('2026-01-15', 'mensal', '2026-02-10', 5),
        );
    }

    public function test_31_01_mensal_sem_primeiro_vencimento_nao_estoura_nem_gruda(): void
    {
        $this->assertSame(
            ['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30'],
            P::vencimentos('2026-01-31', 'mensal', null, 5),
        );
    }

    public function test_31_01_mensal_com_primeiro_vencimento_no_fim_de_fevereiro(): void
    {
        // A exceção do fim de mês: 28/02 e depois o dia do início (31), cortado no que o mês tem.
        $this->assertSame(
            ['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'],
            P::vencimentos('2026-01-31', 'mensal', '2026-02-28', 4),
        );
        // Padrão e explícito dão o mesmo.
        $this->assertSame(P::vencimentos('2026-01-31', 'mensal', null, 12), P::vencimentos('2026-01-31', 'mensal', '2026-02-28', 12));
    }

    public function test_31_01_mensal_com_primeiro_vencimento_no_dia_do_inicio(): void
    {
        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'],
            P::vencimentos('2026-01-31', 'mensal', '2026-01-31', 4),
        );
    }

    public function test_primeiro_vencimento_no_dia_do_inicio(): void
    {
        $this->assertSame(
            ['2026-03-05', '2026-04-05', '2026-05-05'],
            P::vencimentos('2026-03-05', 'mensal', '2026-03-05', 3),
        );
    }

    public function test_29_02_anual(): void
    {
        $this->assertSame(
            ['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29', '2033-02-28'],
            P::vencimentos('2028-02-29', 'anual', null, 5),
        );
        $this->assertSame(
            ['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'],
            P::vencimentos('2028-02-29', 'anual', '2028-02-29', 5),
        );
    }

    public function test_contrato_antigo_sem_primeiro_vencimento_e_inicio_mais_k_periodos(): void
    {
        $this->assertSame(
            ['2026-02-15', '2026-03-15', '2026-04-15'],
            P::vencimentos('2026-01-15', 'mensal', null, 3),
        );
        $this->assertSame(['2027-01-15', '2028-01-15'], P::vencimentos('2026-01-15', 'anual', null, 2));
    }

    public function test_vencidas_ate_um_dia_inclusive(): void
    {
        // N = 24 parcelas mensais de 01/01/2026, com a 1ª em 01/02/2026: a 23ª vence em 01/12/2027.
        $this->assertSame(23, P::vencidasAte('2026-01-01', 'mensal', null, 24, '2027-12-01'));
        $this->assertSame(22, P::vencidasAte('2026-01-01', 'mensal', null, 24, '2027-11-30'));
        $this->assertSame(0, P::vencidasAte('2026-01-01', 'mensal', null, 24, '2026-01-31'));
        $this->assertSame(1, P::vencidasAte('2026-01-01', 'mensal', null, 24, '2026-02-01'));
        $this->assertSame(24, P::vencidasAte('2026-01-01', 'mensal', null, 24, '2030-01-01'));
        // Com o 1º vencimento no dia do início, a 1ª já venceu no próprio dia.
        $this->assertSame(1, P::vencidasAte('2026-01-01', 'mensal', '2026-01-01', 7, '2026-01-01'));
        // O contrato de 5 parcelas nunca passa de 5.
        $this->assertSame(5, P::vencidasAte('2026-01-10', 'mensal', null, 5, '2040-01-01'));
    }

    public function test_parcelas_antes_no_limite_e_acima(): void
    {
        P::conferirParcelasAntes(0, 23);
        P::conferirParcelasAntes(23, 23);
        P::conferirParcelasAntes(0, 0);
        $this->addToAssertionCount(3);

        $this->recusa('Só 23 parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo 23.', fn () => P::conferirParcelasAntes(24, 23));
        $this->recusa('Só 7 parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo 7.', fn () => P::conferirParcelasAntes(9, 7));
        $this->recusa('Só 1 parcela venceu até hoje: as pagas antes do Bovino podem ser no máximo 1.', fn () => P::conferirParcelasAntes(2, 1));
        $this->recusa('Nenhuma parcela venceu até hoje: não há parcela paga antes do Bovino.', fn () => P::conferirParcelasAntes(1, 0));
        $this->recusa('Só 5 parcelas venceram até hoje: as pagas antes do Bovino podem ser no máximo 5.', fn () => P::conferirParcelasAntes(-1, 5));
    }

    private function recusa(string $frase, callable $acao): void
    {
        try {
            $acao();
        } catch (DomainException $e) {
            $this->assertSame($frase, $e->getMessage());

            return;
        }
        $this->fail('Era para recusar com: '.$frase);
    }
}
