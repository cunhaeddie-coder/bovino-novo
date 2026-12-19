<?php

namespace Tests\Feature\VerticalFuncionarios;

use App\Models\Fazenda;
use App\Models\Funcionario;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\FuncionarioService;
use App\Support\HojeDaFazenda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * LFR8 (E4-A6.08): a contratação grava o dia (00:00:00), nunca depois de hoje no horário da fazenda e só em data; a leitura traz quem
 * contratou e quem desligou, lidos do evento do próprio registro. Valores e dias diferentes entre si (R3).
 */
class ContratacaoComODiaTest extends TestCase
{
    use RefreshDatabase;

    private Fazenda $fazenda;

    private Usuario $dona;

    private Usuario $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fazenda = Fazenda::create(['nome' => 'Fazenda Alegria', 'estado' => 'GO']);
        $this->dona = Usuario::create(['nome' => 'Ana Dona', 'email' => 'ana@func.test']);
        $this->gerente = Usuario::create(['nome' => 'Beto Gerente', 'email' => 'beto@func.test']);
        Papel::create(['usuario_id' => $this->dona->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'dono']);
        Papel::create(['usuario_id' => $this->gerente->id, 'fazenda_id' => $this->fazenda->id, 'papel' => 'gerente']);
    }

    private function como(Usuario $u): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$u->createToken('t')->plainTextToken);
    }

    private function contratar(Usuario $quem, array $troca = [])
    {
        return $this->como($quem)->postJson('/api/funcionarios', $troca + [
            'fazenda_id' => $this->fazenda->id, 'nome' => 'Joaquim Peão', 'cargo' => 'Peão', 'salario' => 2310.00,
            'data_contratacao' => '2026-09-10', 'chave_idempotencia' => 'func-'.uniqid(),
        ]);
    }

    public function test_grava_o_dia_as_00_00_00_mesmo_quando_o_site_manda_a_hora(): void
    {
        $this->contratar($this->gerente, ['data_contratacao' => '2026-09-10 08:45:00', 'chave_idempotencia' => 'f1'])->assertCreated();
        $this->contratar($this->gerente, ['data_contratacao' => '2026-08-02', 'nome' => 'Rui Tropeiro', 'salario' => 2875.50, 'chave_idempotencia' => 'f2'])->assertCreated();

        $this->assertSame('2026-09-10 00:00:00', Funcionario::where('chave_idempotencia', 'f1')->firstOrFail()->data_contratacao->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-02 00:00:00', Funcionario::where('chave_idempotencia', 'f2')->firstOrFail()->data_contratacao->format('Y-m-d H:i:s'));
    }

    public function test_texto_livre_e_o_dia_depois_de_hoje_sao_recusados_e_nada_nasce(): void
    {
        $hoje = HojeDaFazenda::de($this->fazenda->id)->data();
        $amanha = Carbon::parse($hoje)->addDay()->format('Y-m-d');

        $this->contratar($this->gerente, ['data_contratacao' => 'ontem de manhã', 'chave_idempotencia' => 'f1'])->assertStatus(422);
        $this->contratar($this->gerente, ['data_contratacao' => '10/09/2026', 'chave_idempotencia' => 'f2'])->assertStatus(422);
        $this->contratar($this->gerente, ['data_contratacao' => $amanha, 'chave_idempotencia' => 'f3'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'A data não pode ser depois de hoje.');

        $this->assertSame(0, Funcionario::count());
        $this->contratar($this->gerente, ['data_contratacao' => $hoje, 'chave_idempotencia' => 'f4'])->assertCreated();
    }

    public function test_o_dia_de_hoje_e_o_da_fazenda_nao_o_do_servidor(): void
    {
        // 01h30 de Brasília do dia 20: na fazenda do Acre (UTC-5) ainda é dia 19, e o dia 20 é "amanhã".
        $acre = Fazenda::create(['nome' => 'Fazenda do Acre', 'estado' => 'AC', 'fuso' => 'America/Rio_Branco']);
        Papel::create(['usuario_id' => $this->dona->id, 'fazenda_id' => $acre->id, 'papel' => 'dono']);
        Carbon::setTestNow(Carbon::parse('2026-12-20 01:30:00', 'America/Sao_Paulo'));
        try {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('A data não pode ser depois de hoje.');
            app(FuncionarioService::class)->contratar($this->dona->id, $acre->id, 'Rui do Acre', 'Peão', 2100.00, '2026-12-20', 'f-acre');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_leitura_traz_quem_contratou_e_quem_desligou_com_dois_usuarios_diferentes(): void
    {
        $id = $this->contratar($this->gerente, ['chave_idempotencia' => 'f1', 'data_contratacao' => '2026-09-10'])->assertCreated()->json('funcionario.id');
        $this->contratar($this->dona, ['chave_idempotencia' => 'f2', 'nome' => 'Rui Tropeiro', 'salario' => 2875.50, 'data_contratacao' => '2026-08-02'])->assertCreated();
        $this->como($this->dona)->postJson("/api/funcionarios/{$id}/desligar", ['fazenda_id' => $this->fazenda->id, 'data_desligamento' => '2026-10-05'])->assertOk();

        $lista = collect($this->como($this->gerente)->getJson('/api/funcionarios?fazenda_id='.$this->fazenda->id)->assertOk()->json('funcionarios'))->keyBy('nome');

        $this->assertSame('Beto Gerente', $lista['Joaquim Peão']['registrado_por']);
        $this->assertSame(['em' => '2026-10-05', 'por' => 'Ana Dona'], $lista['Joaquim Peão']['desligado']);
        $this->assertSame('Ana Dona', $lista['Rui Tropeiro']['registrado_por']);
        $this->assertNull($lista['Rui Tropeiro']['desligado']);
        $this->assertEquals(2310.00, (float) $lista['Joaquim Peão']['salario'], 'nada gravado muda');
    }

    public function test_funcionario_antigo_sem_evento_da_quem_nulo_nunca_um_objeto(): void
    {
        Funcionario::create(['fazenda_id' => $this->fazenda->id, 'nome' => 'Antigo', 'cargo' => 'Peão', 'salario' => 1980.00, 'data_contratacao' => '2025-01-10 00:00:00', 'status' => 'ativo', 'chave_idempotencia' => 'antigo']);

        $lista = $this->como($this->gerente)->getJson('/api/funcionarios?fazenda_id='.$this->fazenda->id)->assertOk()->json('funcionarios');

        $this->assertNull($lista[0]['registrado_por']);
        $this->assertNull($lista[0]['desligado']);
    }
}
