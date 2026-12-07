<?php

namespace Tests\Feature\VerticalConta;

use App\Models\EventoConta;
use App\Models\Usuario;
use App\Services\HistoricoDaConta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use LogicException;
use Tests\TestCase;

/**
 * Histórico da conta (DA3): tabela eventos_conta, só se acrescenta.
 * Contrato: HistoricoDaConta::registrar(Usuario $conta, ?Usuario $autor, string $tipo, array $dados = []): EventoConta
 */
class HistoricoDaContaTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $ana;

    private Usuario $beto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = Usuario::create(['nome' => 'Ana Prado', 'email' => 'ana.prado@exemplo.com.br']);
        $this->beto = Usuario::create(['nome' => 'Beto Lima', 'email' => 'beto.lima@exemplo.com.br']);
    }

    public function test_registra_tipo_dados_e_autor(): void
    {
        $evento = app(HistoricoDaConta::class)->registrar($this->ana, $this->beto, 'nome_trocado', ['antes' => 'Ana', 'depois' => 'Ana Prado']);

        $this->assertInstanceOf(EventoConta::class, $evento);
        $this->assertDatabaseHas('eventos_conta', [
            'id' => $evento->id,
            'usuario_id' => $this->ana->id,
            'autor_id' => $this->beto->id,
            'tipo' => 'nome_trocado',
        ]);
        $this->assertSame(['antes' => 'Ana', 'depois' => 'Ana Prado'], $evento->fresh()->dados);
    }

    public function test_autor_nulo_e_a_agencia_e_dados_sao_opcionais(): void
    {
        $evento = app(HistoricoDaConta::class)->registrar($this->ana, null, 'senha_redefinida_pela_agencia');

        $this->assertNull($evento->fresh()->autor_id);
        $this->assertSame('senha_redefinida_pela_agencia', $evento->tipo);
    }

    public function test_guarda_endereco_e_navegador_da_requisicao(): void
    {
        $this->app->instance('request', Request::create('/api/x', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_USER_AGENT' => 'NavegadorDeProva/7.1',
        ]));

        $evento = app(HistoricoDaConta::class)->registrar($this->beto, $this->beto, 'senha_trocada');

        $this->assertSame('203.0.113.9', $evento->fresh()->ip);
        $this->assertSame('NavegadorDeProva/7.1', $evento->fresh()->user_agent);
    }

    public function test_evento_nao_se_altera(): void
    {
        $evento = app(HistoricoDaConta::class)->registrar($this->ana, $this->ana, 'email_confirmado', ['email' => 'ana.prado@exemplo.com.br']);

        $this->expectException(LogicException::class);
        $evento->update(['tipo' => 'senha_trocada']);
    }

    public function test_evento_nao_se_apaga(): void
    {
        $evento = app(HistoricoDaConta::class)->registrar($this->ana, $this->ana, 'conta_criada');

        try {
            $evento->delete();
            $this->fail('Apagar um evento da conta deveria lançar LogicException.');
        } catch (LogicException) {
            $this->assertDatabaseHas('eventos_conta', ['id' => $evento->id]);
        }
    }
}
