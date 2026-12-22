<?php

namespace Tests\Feature\VerticalFuncionarios;

use App\Models\EventoDominio;
use App\Models\Fazenda;
use App\Models\Funcionario;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\FuncionarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DS1: o segundo desligamento do mesmo funcionário recebe o que já valeu, com um evento só. A corrida de verdade é da prova em MySQL do
 * laboratório (D1, provas 64 e 65); aqui, o outro pedido entra entre a primeira leitura e a trava. Dias diferentes entre si (R3).
 */
class DesligarDuasVezesTest extends TestCase
{
    use RefreshDatabase;

    private int $fazenda;

    private int $dona;

    private int $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'GO'])->id;
        $this->dona = Usuario::create(['nome' => 'Ana Dona'])->id;
        $this->gerente = Usuario::create(['nome' => 'Beto Gerente'])->id;
        Papel::create(['usuario_id' => $this->dona, 'fazenda_id' => $this->fazenda, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente, 'fazenda_id' => $this->fazenda, 'papel' => 'gerente']);
    }

    private function joaquim(): Funcionario
    {
        return app(FuncionarioService::class)->contratar($this->dona, $this->fazenda, 'Joaquim Peão', 'Peão', 2310.75, '2026-02-03', 'func-ds1')['funcionario'];
    }

    private function conferirSoODaDona(Funcionario $resposta): void
    {
        $this->assertSame('desligado', $resposta->status);
        $this->assertSame('2026-05-14', $resposta->data_desligamento->format('Y-m-d'));
        $this->assertSame('2026-05-14', Funcionario::findOrFail($resposta->id)->data_desligamento->format('Y-m-d'));
        $eventos = EventoDominio::where('fazenda_id', $this->fazenda)->where('tipo', 'funcionario_desligado')->get();
        $this->assertCount(1, $eventos);
        $this->assertSame($this->dona, (int) $eventos[0]->usuario_id);
    }

    public function test_desligar_de_novo_com_outro_dia_devolve_o_primeiro_desligamento(): void
    {
        $id = $this->joaquim()->id;
        app(FuncionarioService::class)->desligar($this->dona, $id, '2026-05-14');

        $this->conferirSoODaDona(app(FuncionarioService::class)->desligar($this->gerente, $id, '2026-06-22'));
    }

    public function test_o_desligamento_que_entra_depois_da_primeira_leitura_e_o_que_vale(): void
    {
        $id = $this->joaquim()->id;
        $entrou = false;
        Funcionario::retrieved(function () use (&$entrou, $id) {
            if (! $entrou) {
                $entrou = true;
                app(FuncionarioService::class)->desligar($this->dona, $id, '2026-05-14');
            }
        });

        $resposta = app(FuncionarioService::class)->desligar($this->gerente, $id, '2026-06-22');

        $this->assertTrue($entrou);
        $this->conferirSoODaDona($resposta);
    }
}
