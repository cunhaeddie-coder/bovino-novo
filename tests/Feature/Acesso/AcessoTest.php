<?php

namespace Tests\Feature\Acesso;

use App\Exceptions\FazendaNaoEncontrada;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use App\Services\Acesso;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DA12 (item 4, T32): um lugar só decide o acesso. Operar é dono ou gerente com papel ativo numa fazenda não apagada;
 * dono é só o dono. Toda recusa é a mesma, com o `codigo` e sem número: a fazenda que não existe, a de outra pessoa,
 * a apagada e a de quem foi tirado não se distinguem.
 */
class AcessoTest extends TestCase
{
    use RefreshDatabase;

    private const RECUSA = ['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'];

    /** Criado na hora, para os testes que chamam a rota de verdade falharem pela regra e não pela classe que falta. */
    private function acesso(): Acesso
    {
        return new Acesso;
    }

    private function pessoa(string $nome): Usuario
    {
        return Usuario::create(['nome' => $nome, 'email' => strtolower($nome).'@acesso.test']);
    }

    private function fazenda(string $nome, ?Titular $titular = null): Fazenda
    {
        return Fazenda::create(['nome' => $nome, 'estado' => 'GO', 'titular_id' => $titular?->id]);
    }

    private function titular(string $documento): Titular
    {
        return Titular::create(['documento' => $documento, 'tipo_documento' => 'cpf']);
    }

    private function papel(Usuario $pessoa, Fazenda $fazenda, string $papel): Papel
    {
        return Papel::create(['usuario_id' => $pessoa->id, 'fazenda_id' => $fazenda->id, 'papel' => $papel]);
    }

    private function encerrado(Usuario $pessoa, Fazenda $fazenda, string $papel): Papel
    {
        return Papel::create([
            'usuario_id' => $pessoa->id, 'fazenda_id' => $fazenda->id, 'papel' => $papel,
            'ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => 'tirado',
        ]);
    }

    private function apagar(Fazenda $fazenda): void
    {
        $fazenda->forceFill(['apagada_em' => now()])->save();
    }

    /** @return array{0: string, 1: int} a mensagem e o número da fazenda da recusa */
    private function recusa(callable $acao): array
    {
        try {
            $acao();
        } catch (FazendaNaoEncontrada $e) {
            $this->assertInstanceOf(DomainException::class, $e);

            return [$e->getMessage(), 0];
        }
        $this->fail('esperava a recusa de fazenda não encontrada, nenhuma foi lançada.');
    }

    private function token(Usuario $pessoa): string
    {
        return $pessoa->createToken('teste')->plainTextToken;
    }

    // --- operar

    public function test_operar_passa_para_o_dono_e_para_o_gerente_com_papel_ativo(): void
    {
        $fazenda = $this->fazenda('Boa Vista');
        $dona = $this->pessoa('Ana');
        $gerente = $this->pessoa('Beto');
        $this->papel($dona, $fazenda, 'dono');
        $this->papel($gerente, $fazenda, 'gerente');

        $this->acesso()->garantirOperar($dona->id, $fazenda->id);
        $this->acesso()->garantirOperar($gerente->id, $fazenda->id);
        $this->addToAssertionCount(1);
    }

    public function test_operar_recusa_do_mesmo_jeito_papel_encerrado_fazenda_apagada_sem_papel_e_fazenda_inexistente(): void
    {
        $viva = $this->fazenda('Boa Vista');
        $apagada = $this->fazenda('Cerrado');
        $outra = $this->fazenda('Pantanal');
        $ana = $this->pessoa('Ana');
        $beto = $this->pessoa('Beto');
        $carla = $this->pessoa('Carla');
        $this->encerrado($ana, $viva, 'dono');
        $this->papel($beto, $apagada, 'dono');
        $this->apagar($apagada);
        $this->papel($carla, $outra, 'dono');

        $mensagens = [
            'papel encerrado' => $this->recusa(fn () => $this->acesso()->garantirOperar($ana->id, $viva->id)),
            'fazenda apagada' => $this->recusa(fn () => $this->acesso()->garantirOperar($beto->id, $apagada->id)),
            'sem papel nessa fazenda' => $this->recusa(fn () => $this->acesso()->garantirOperar($carla->id, $viva->id)),
            'fazenda inexistente' => $this->recusa(fn () => $this->acesso()->garantirOperar($carla->id, 987654)),
        ];

        foreach ($mensagens as $caso => [$mensagem]) {
            $this->assertSame('Fazenda não encontrada.', $mensagem, $caso);
            $this->assertDoesNotMatchRegularExpression('/\d/', $mensagem, "{$caso}: a recusa não leva número");
        }
    }

    public function test_a_recusa_vira_422_com_o_codigo_e_o_corpo_e_o_mesmo_nos_quatro_casos(): void
    {
        $viva = $this->fazenda('Boa Vista');
        $apagada = $this->fazenda('Cerrado');
        $outra = $this->fazenda('Pantanal');
        $ana = $this->pessoa('Ana');
        $beto = $this->pessoa('Beto');
        $carla = $this->pessoa('Carla');
        $this->encerrado($ana, $viva, 'gerente');
        $this->papel($beto, $apagada, 'dono');
        $this->apagar($apagada);
        $this->papel($carla, $outra, 'dono');

        $pedidos = [
            'papel encerrado' => [$ana, $viva->id],
            'fazenda apagada' => [$beto, $apagada->id],
            'sem papel' => [$carla, $viva->id],
            'fazenda inexistente' => [$carla, 987654],
        ];
        foreach ($pedidos as $caso => [$pessoa, $fazendaId]) {
            $resposta = $this->withToken($this->token($pessoa))->getJson('/api/animais?fazenda_id='.$fazendaId);
            $resposta->assertStatus(422);
            $this->assertSame(self::RECUSA, $resposta->json(), $caso);
            $this->assertDoesNotMatchRegularExpression('/\d/', (string) $resposta->json('mensagem'), "{$caso}: sem número de fazenda");
        }
    }

    public function test_o_gerente_passa_numa_rota_de_operar_pelo_pedido_real(): void
    {
        $fazenda = $this->fazenda('Boa Vista');
        $gerente = $this->pessoa('Beto');
        $this->papel($gerente, $fazenda, 'gerente');

        $this->withToken($this->token($gerente))->getJson('/api/animais?fazenda_id='.$fazenda->id)->assertOk();
    }

    // --- dono

    public function test_dono_passa_e_gerente_recebe_a_mesma_recusa(): void
    {
        $fazenda = $this->fazenda('Boa Vista');
        $dona = $this->pessoa('Ana');
        $gerente = $this->pessoa('Beto');
        $ex = $this->pessoa('Carla');
        $this->papel($dona, $fazenda, 'dono');
        $this->papel($gerente, $fazenda, 'gerente');
        $this->encerrado($ex, $fazenda, 'dono');

        $this->acesso()->garantirDono($dona->id, $fazenda->id);
        $this->assertSame('Fazenda não encontrada.', $this->recusa(fn () => $this->acesso()->garantirDono($gerente->id, $fazenda->id))[0]);
        $this->assertSame('Fazenda não encontrada.', $this->recusa(fn () => $this->acesso()->garantirDono($ex->id, $fazenda->id))[0]);
        $this->assertSame('Fazenda não encontrada.', $this->recusa(fn () => $this->acesso()->garantirDono($dona->id, 987654))[0]);
    }

    public function test_dono_de_fazenda_apagada_e_recusado(): void
    {
        $fazenda = $this->fazenda('Boa Vista');
        $dona = $this->pessoa('Ana');
        $this->papel($dona, $fazenda, 'dono');
        $this->apagar($fazenda);

        $this->assertSame('Fazenda não encontrada.', $this->recusa(fn () => $this->acesso()->garantirDono($dona->id, $fazenda->id))[0]);
    }

    // --- dono do titular

    public function test_dono_do_titular_passa_com_uma_fazenda_ativa_mesmo_que_outra_do_titular_tenha_sido_apagada(): void
    {
        $titular = $this->titular('52998224725');
        $viva = $this->fazenda('Boa Vista', $titular);
        $morta = $this->fazenda('Cerrado', $titular);
        $dona = $this->pessoa('Ana');
        $this->papel($dona, $viva, 'dono');
        $this->papel($dona, $morta, 'dono');
        $this->apagar($morta);

        $this->acesso()->garantirDonoDoTitular($dona->id, $titular->id);
        $this->addToAssertionCount(1);
    }

    public function test_dono_do_titular_recusa_gerente_ex_dono_fazenda_apagada_outro_titular_e_titular_inexistente(): void
    {
        $titular = $this->titular('52998224725');
        $outroTitular = $this->titular('39053344705');
        $fazenda = $this->fazenda('Boa Vista', $titular);
        $apagada = $this->fazenda('Cerrado', $titular);
        $deOutro = $this->fazenda('Pantanal', $outroTitular);
        $gerente = $this->pessoa('Beto');
        $ex = $this->pessoa('Carla');
        $soDaApagada = $this->pessoa('Davi');
        $donoDeOutro = $this->pessoa('Eva');
        $this->papel($gerente, $fazenda, 'gerente');
        $this->encerrado($ex, $fazenda, 'dono');
        $this->papel($soDaApagada, $apagada, 'dono');
        $this->apagar($apagada);
        $this->papel($donoDeOutro, $deOutro, 'dono');

        $casos = [
            'gerente' => $this->recusa(fn () => $this->acesso()->garantirDonoDoTitular($gerente->id, $titular->id)),
            'ex-dono' => $this->recusa(fn () => $this->acesso()->garantirDonoDoTitular($ex->id, $titular->id)),
            'dono só de fazenda apagada' => $this->recusa(fn () => $this->acesso()->garantirDonoDoTitular($soDaApagada->id, $titular->id)),
            'dono de outro titular' => $this->recusa(fn () => $this->acesso()->garantirDonoDoTitular($donoDeOutro->id, $titular->id)),
            'titular inexistente' => $this->recusa(fn () => $this->acesso()->garantirDonoDoTitular($donoDeOutro->id, 987654)),
        ];
        foreach ($casos as $caso => [$mensagem]) {
            $this->assertSame('Fazenda não encontrada.', $mensagem, $caso);
        }
    }
}
