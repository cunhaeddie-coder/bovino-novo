<?php

namespace Tests\Unit;

use App\Support\GruposDeAnimais;
use DomainException;
use PHPUnit\Framework\TestCase;

class GruposDeAnimaisTest extends TestCase
{
    private function recusa(callable $fn, string $mensagem): void
    {
        try {
            $fn();
            $this->fail('Era esperada uma DomainException: '.$mensagem);
        } catch (DomainException $e) {
            $this->assertStringContainsString($mensagem, $e->getMessage());
        }
    }

    // ---- Compra ----

    public function test_compra_expande_preco_por_cabeca_e_valor_total_na_ordem_dos_grupos(): void
    {
        $animais = GruposDeAnimais::paraCompra([
            ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'preco_por_cabeca' => '2350.00'],
            ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'jovem', 'valor_total' => '10000.00'],
        ]);

        $this->assertSame([
            ['valor' => '2350.00', 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'mae_indice' => null],
            ['valor' => '2350.00', 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => 'Nelore', 'mae_indice' => null],
            ['valor' => '3333.33', 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => null, 'mae_indice' => null],
            ['valor' => '3333.33', 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => null, 'mae_indice' => null],
            ['valor' => '3333.34', 'sexo' => 'femea', 'categoria' => 'jovem', 'raca' => null, 'mae_indice' => null],
        ], $animais);
    }

    public function test_compra_com_pares_poe_a_cria_logo_depois_da_mae_com_mae_indice(): void
    {
        $animais = GruposDeAnimais::paraCompra([
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto', 'preco_por_cabeca' => '5100.50'],
            ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Angus', 'preco_por_cabeca' => '4200.00',
                'cria' => ['sexo' => 'a_sexar', 'raca' => 'Angus', 'valor_total' => '3601.00']],
        ]);

        $this->assertCount(5, $animais);
        $this->assertSame(['5100.50', null], [$animais[0]['valor'], $animais[0]['mae_indice']]);
        $this->assertSame(['4200.00', 'femea', 'adulto', null], [$animais[1]['valor'], $animais[1]['sexo'], $animais[1]['categoria'], $animais[1]['mae_indice']]);
        // 3601,00 por 2 crias = 1800,50 + 1800,50
        $this->assertSame(['1800.50', 'a_sexar', 'bezerro', 'Angus', 1], [$animais[2]['valor'], $animais[2]['sexo'], $animais[2]['categoria'], $animais[2]['raca'], $animais[2]['mae_indice']]);
        $this->assertSame(['4200.00', null], [$animais[3]['valor'], $animais[3]['mae_indice']]);
        $this->assertSame(['1800.50', 3], [$animais[4]['valor'], $animais[4]['mae_indice']]);
    }

    public function test_cria_com_valor_total_que_nao_divide_exato_deixa_o_resto_na_ultima(): void
    {
        $animais = GruposDeAnimais::paraCompra([
            ['quantidade' => 3, 'sexo' => 'femea', 'categoria' => 'jovem', 'preco_por_cabeca' => '2000.00',
                'cria' => ['sexo' => 'macho', 'valor_total' => '1000.00']],
        ]);

        $this->assertSame(['333.33', '333.33', '333.34'], [$animais[1]['valor'], $animais[3]['valor'], $animais[5]['valor']]);
    }

    public function test_compra_exige_exatamente_um_dos_precos(): void
    {
        $base = ['quantidade' => 2, 'sexo' => 'macho', 'categoria' => 'jovem'];
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$base]), 'Grupo 1: informe preco_por_cabeca ou valor_total');
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$base + ['preco_por_cabeca' => '10.00', 'valor_total' => '20.00']]), 'Grupo 1: informe só um');
    }

    public function test_compra_recusa_valor_total_que_deixa_animal_sem_valor(): void
    {
        $this->recusa(fn () => GruposDeAnimais::paraCompra([
            ['quantidade' => 3, 'sexo' => 'macho', 'categoria' => 'jovem', 'valor_total' => '0.02'],
        ]), 'Grupo 1:');
    }

    public function test_compra_recusa_mae_que_nao_e_femea_jovem_ou_adulta(): void
    {
        $cria = ['sexo' => 'macho', 'preco_por_cabeca' => '100.00'];
        foreach ([['macho', 'adulto'], ['a_sexar', 'adulto'], ['femea', 'bezerro']] as [$sexo, $categoria]) {
            $this->recusa(fn () => GruposDeAnimais::paraCompra([
                ['quantidade' => 1, 'sexo' => $sexo, 'categoria' => $categoria, 'preco_por_cabeca' => '100.00', 'cria' => $cria],
            ]), 'Grupo 1: a mãe precisa ser fêmea');
        }
    }

    public function test_cria_valida_sexo_e_preco(): void
    {
        $mae = ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => '100.00'];
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$mae + ['cria' => ['sexo' => 'outro', 'preco_por_cabeca' => '1.00']]]), 'Grupo 1: sexo da cria');
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$mae + ['cria' => ['sexo' => 'macho']]]), 'Grupo 1: cria: informe preco_por_cabeca ou valor_total');
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$mae + ['cria' => 'x']]), 'Grupo 1: cria inválida');
    }

    // ---- Rebanho existente ----

    public function test_rebanho_existente_expande_valor_por_cabeca(): void
    {
        $animais = GruposDeAnimais::paraRebanhoExistente([
            ['quantidade' => 2, 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => '  Gir   Leiteiro ', 'valor_por_cabeca' => '3100.00'],
            ['quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'valor_por_cabeca' => 950.5],
        ]);

        $this->assertSame([
            ['valor' => '3100.00', 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir Leiteiro', 'mae_indice' => null],
            ['valor' => '3100.00', 'sexo' => 'femea', 'categoria' => 'adulto', 'raca' => 'Gir Leiteiro', 'mae_indice' => null],
            ['valor' => '950.50', 'sexo' => 'a_sexar', 'categoria' => 'bezerro', 'raca' => null, 'mae_indice' => null],
        ], $animais);
    }

    public function test_rebanho_existente_so_aceita_valor_por_cabeca_e_sem_cria(): void
    {
        $base = ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'adulto'];
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([$base]), 'Grupo 1: informe valor_por_cabeca');
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([$base + ['valor_por_cabeca' => '10.00', 'valor_total' => '10.00']]), 'Grupo 1: no rebanho existente só vale valor_por_cabeca');
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([$base + ['preco_por_cabeca' => '10.00']]), 'Grupo 1: no rebanho existente só vale valor_por_cabeca');
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([$base + ['valor_por_cabeca' => '10.00', 'cria' => ['sexo' => 'macho', 'preco_por_cabeca' => '1.00']]]), 'Grupo 1: cria só existe na compra');
    }

    // ---- Regras comuns ----

    public function test_reprodutor_so_macho_aponta_o_grupo(): void
    {
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'reprodutor', 'valor_por_cabeca' => '9000.00'],
            ['quantidade' => 1, 'sexo' => 'femea', 'categoria' => 'reprodutor', 'valor_por_cabeca' => '9000.00'],
        ]), 'Grupo 2: reprodutor é só macho.');
        $this->recusa(fn () => GruposDeAnimais::paraCompra([
            ['quantidade' => 1, 'sexo' => 'a_sexar', 'categoria' => 'reprodutor', 'preco_por_cabeca' => '9000.00'],
        ]), 'Grupo 1: reprodutor é só macho.');
    }

    public function test_quantidade_sexo_categoria_raca_e_valor_invalidos(): void
    {
        $ok = ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'valor_por_cabeca' => '10.00'];
        $r = fn (array $g) => fn () => GruposDeAnimais::paraRebanhoExistente([$ok, $g + $ok]);

        $this->recusa($r(['quantidade' => 0]), 'Grupo 2: quantidade');
        $this->recusa($r(['quantidade' => 1.5]), 'Grupo 2: quantidade');
        $this->recusa($r(['quantidade' => '3x']), 'Grupo 2: quantidade');
        $this->recusa($r(['sexo' => 'boi']), 'Grupo 2: sexo');
        $this->recusa($r(['categoria' => 'touro']), 'Grupo 2: categoria');
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([['quantidade' => 1, 'sexo' => 'macho', 'valor_por_cabeca' => '1.00']]), 'Grupo 1: categoria');
        $this->recusa($r(['raca' => str_repeat('a', 61)]), 'Grupo 2: raça');
        $this->recusa($r(['valor_por_cabeca' => '0.00']), 'Grupo 2: valor_por_cabeca: valor deve ser maior que zero');
        $this->recusa($r(['valor_por_cabeca' => '-5.00']), 'Grupo 2: valor_por_cabeca');
        $this->recusa($r(['valor_por_cabeca' => '10.005']), 'Grupo 2: valor_por_cabeca');
        $this->recusa($r(['valor_por_cabeca' => 'abc']), 'Grupo 2: valor_por_cabeca');
    }

    public function test_raca_vazia_ou_so_espacos_vira_nula_e_sessenta_caracteres_passam(): void
    {
        $animais = GruposDeAnimais::paraRebanhoExistente([
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => '   ', 'valor_por_cabeca' => '10.00'],
            ['quantidade' => 1, 'sexo' => 'macho', 'categoria' => 'jovem', 'raca' => str_repeat('b', 60), 'valor_por_cabeca' => '10.00'],
        ]);
        $this->assertNull($animais[0]['raca']);
        $this->assertSame(60, mb_strlen($animais[1]['raca']));
    }

    public function test_lista_vazia_ou_grupo_que_nao_e_lista_e_recusado(): void
    {
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([]), 'Informe ao menos um grupo');
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente(['x']), 'Grupo 1: inválido');
    }

    public function test_limite_de_mil_animais_conta_as_crias(): void
    {
        $g = ['quantidade' => 1000, 'sexo' => 'macho', 'categoria' => 'jovem', 'valor_por_cabeca' => '10.00'];
        $this->assertCount(1000, GruposDeAnimais::paraRebanhoExistente([$g]));
        $this->recusa(fn () => GruposDeAnimais::paraRebanhoExistente([$g, ['quantidade' => 1] + $g]), 'limite de 1.000 animais');

        $par = ['quantidade' => 501, 'sexo' => 'femea', 'categoria' => 'adulto', 'preco_por_cabeca' => '100.00',
            'cria' => ['sexo' => 'a_sexar', 'preco_por_cabeca' => '50.00']];
        $this->recusa(fn () => GruposDeAnimais::paraCompra([$par]), 'limite de 1.000 animais');
        $par['quantidade'] = 500;
        $this->assertCount(1000, GruposDeAnimais::paraCompra([$par]));
    }
}
