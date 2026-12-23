<?php

namespace Tests\Feature\VerticalKyc;

use App\Models\Kyc;
use App\Models\SuspensaoDeVerificacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\VerticalKyc\Concerns\PreparaSuspensao;
use Tests\TestCase;

/** E5-A3.13: os comandos `verificacoes:suspender` e `verificacoes:reativar`. */
class ComandosDaSuspensaoTest extends TestCase
{
    use PreparaSuspensao;
    use RefreshDatabase;

    private const SO_A_EQUIPE = 'Só uma conta da equipe Bovino suspende ou reativa uma verificação.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRibeiro();
        Mail::fake();
    }

    private function situacao(): string
    {
        return Kyc::where('titular_id', $this->ribeiro->id)->value('status');
    }

    public function test_suspende_pelo_cnpj_e_reativa_pelo_numero(): void
    {
        $this->artisan('verificacoes:suspender', ['titular' => '11.222.333/0001-81', 'motivo' => 'embargo_ibama', '--por' => 'EQUIPE@bovino.agr.br'])
            ->expectsOutput("Verificação de Ribeiro Agropecuária Ltda. (titular {$this->ribeiro->id}) suspensa: embargo do IBAMA.")
            ->assertSuccessful();
        $this->assertSame('suspenso', $this->situacao());
        $this->assertSame($this->admin, SuspensaoDeVerificacao::sole()->suspensa_por_usuario_id);

        $this->artisan('verificacoes:reativar', ['titular' => (string) $this->ribeiro->id, '--por' => 'equipe@bovino.agr.br'])
            ->expectsOutput("Verificação de Ribeiro Agropecuária Ltda. (titular {$this->ribeiro->id}) reativada. Os anúncios precisam ser publicados de novo.")
            ->assertSuccessful();
        $this->assertSame('aprovado', $this->situacao());
    }

    public function test_o_motivo_de_fora_e_recusado_com_os_tres_na_tela(): void
    {
        $this->artisan('verificacoes:suspender', ['titular' => (string) $this->ribeiro->id, 'motivo' => 'calote', '--por' => 'equipe@bovino.agr.br'])
            ->expectsOutput('Motivo inválido: calote. Use um destes:')
            ->expectsOutput('  uso_do_documento (denúncia de uso do documento por outra pessoa)')
            ->expectsOutput('  embargo_ibama (embargo do IBAMA)')
            ->expectsOutput('  informacao_falsa (informação falsa na declaração)')
            ->assertFailed();

        $this->assertSame('aprovado', $this->situacao());
    }

    public function test_sem_por_ou_com_conta_de_fora_da_agencia_recusa(): void
    {
        $titular = (string) $this->ribeiro->id;
        $this->artisan('verificacoes:suspender', ['titular' => $titular, 'motivo' => 'embargo_ibama'])
            ->expectsOutput('Informe --por com o e-mail de uma conta da equipe Bovino.')->assertFailed();
        $this->artisan('verificacoes:suspender', ['titular' => $titular, 'motivo' => 'embargo_ibama', '--por' => 'ana@ribeiro.com'])
            ->expectsOutput(self::SO_A_EQUIPE)->assertFailed();
        $this->artisan('verificacoes:reativar', ['titular' => $titular])
            ->expectsOutput('Informe --por com o e-mail de uma conta da equipe Bovino.')->assertFailed();
        $this->artisan('verificacoes:suspender', ['titular' => '999', 'motivo' => 'embargo_ibama', '--por' => 'equipe@bovino.agr.br'])
            ->expectsOutput('Titular não encontrado: 999.')->assertFailed();

        $this->assertSame('aprovado', $this->situacao());
        $this->assertSame(0, SuspensaoDeVerificacao::count());
        Mail::assertNothingOutgoing();
    }
}
