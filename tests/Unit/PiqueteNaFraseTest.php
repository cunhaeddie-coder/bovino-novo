<?php

namespace Tests\Unit;

use App\Support\PiqueteNaFrase;
use PHPUnit\Framework\TestCase;

class PiqueteNaFraseTest extends TestCase
{
    public function test_nome_comum_ganha_a_palavra_piquete(): void
    {
        $this->assertSame('piquete Grota', PiqueteNaFrase::de('Grota'));
        $this->assertSame('piquete Pasto Velho', PiqueteNaFrase::de('Pasto Velho'));
    }

    public function test_nome_que_ja_comeca_por_piquete_vai_sozinho(): void
    {
        $this->assertSame('Piquete 3', PiqueteNaFrase::de('Piquete 3'));
        $this->assertSame('piquete do meio', PiqueteNaFrase::de('piquete do meio'));
        $this->assertSame('PIQUETE', PiqueteNaFrase::de('PIQUETE'));
        $this->assertSame('Piquete-3', PiqueteNaFrase::de('Piquete-3'));
    }

    public function test_piquetao_e_piqueteiro_nao_contam_como_piquete(): void
    {
        $this->assertSame('piquete Piquetão', PiqueteNaFrase::de('Piquetão'));
        $this->assertSame('piquete Piqueteiro', PiqueteNaFrase::de('Piqueteiro'));
    }

    public function test_espacos_nas_pontas_nao_enganam(): void
    {
        $this->assertSame('Piquete 3', PiqueteNaFrase::de('  Piquete 3 '));
        $this->assertSame('piquete Grota', PiqueteNaFrase::de(' Grota '));
    }
}
