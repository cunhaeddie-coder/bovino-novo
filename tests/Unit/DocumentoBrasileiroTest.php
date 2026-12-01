<?php

namespace Tests\Unit;

use App\Support\DocumentoBrasileiro;
use PHPUnit\Framework\TestCase;

class DocumentoBrasileiroTest extends TestCase
{
    public function test_cpf_validos(): void
    {
        $this->assertTrue(DocumentoBrasileiro::cpfValido('52998224725'));
        $this->assertTrue(DocumentoBrasileiro::cpfValido('11144477735'));
    }

    public function test_cpf_invalidos(): void
    {
        $this->assertFalse(DocumentoBrasileiro::cpfValido('52998224724'), 'segundo digito errado');
        $this->assertFalse(DocumentoBrasileiro::cpfValido('52998224735'), 'primeiro digito errado');
        $this->assertFalse(DocumentoBrasileiro::cpfValido('11111111111'), 'todo igual');
        $this->assertFalse(DocumentoBrasileiro::cpfValido('5299822472'), 'curto');
        $this->assertFalse(DocumentoBrasileiro::cpfValido('529982247250'), 'longo');
        $this->assertFalse(DocumentoBrasileiro::cpfValido('abcdefghijk'), 'letras');
    }

    public function test_cnpj_validos(): void
    {
        $this->assertTrue(DocumentoBrasileiro::cnpjValido('11222333000181'));
        $this->assertTrue(DocumentoBrasileiro::cnpjValido('11444777000161'));
    }

    public function test_cnpj_invalidos(): void
    {
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('11222333000182'), 'segundo digito errado');
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('11222333000191'), 'primeiro digito errado');
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('00000000000000'), 'todo igual');
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('1122233300018'), 'curto');
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('112223330001811'), 'longo');
    }

    public function test_um_cpf_nao_vale_como_cnpj_e_vice_versa(): void
    {
        $this->assertFalse(DocumentoBrasileiro::cnpjValido('52998224725'));
        $this->assertFalse(DocumentoBrasileiro::cpfValido('11222333000181'));
    }
}
