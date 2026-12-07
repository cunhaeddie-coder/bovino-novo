<?php

namespace Tests\Feature\Operacao;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use RuntimeException;
use Tests\Feature\Jornadas\Apoio\MontaElenco;
use Tests\TestCase;

/**
 * RT01 (DAr8): a recusa de regra (DomainException) num pedido à API vira uma linha INFO
 * "Recusa de regra: ...", sem rastro. Fora de pedido, e o que vira 500, continuam ERROR.
 */
class RecusaDeRegraNoRegistroTest extends TestCase
{
    use MontaElenco;
    use RefreshDatabase;

    private function entrarNoElenco(): void
    {
        $this->elencoDoProdutor('Rogério Albuquerque', 'rogerio@pontedepedra.test', 'Fazenda Ponte de Pedra', 'MS', '11144477735');
    }

    public function test_recusa_de_leitura_num_pedido_grava_info_e_nenhum_error(): void
    {
        $this->entrarNoElenco();
        Log::spy();

        $this->ler('/api/piquetes/999999')->assertStatus(422)->assertJsonPath('mensagem', 'Piquete não encontrado.');

        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $contexto = []) => $mensagem === 'Recusa de regra: Piquete não encontrado.'
            && $contexto['metodo'] === 'GET'
            && $contexto['caminho'] === 'api/piquetes/999999'
            && $contexto['usuario_id'] === $this->donoId)->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_recusa_de_gravacao_num_pedido_grava_info_e_nenhum_error(): void
    {
        $this->entrarNoElenco();
        $this->acao('/api/configuracoes/tipos-pastagem', ['nome' => 'Marandu', 'chave_idempotencia' => 'tipo-1'])->assertCreated();
        Log::spy();

        $this->acao('/api/configuracoes/tipos-pastagem', ['nome' => 'Marandu', 'chave_idempotencia' => 'tipo-2'])
            ->assertStatus(422)->assertJsonPath('mensagem', 'Já existe um tipo com este nome.');

        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $contexto = []) => $mensagem === 'Recusa de regra: Já existe um tipo com este nome.'
            && $contexto['metodo'] === 'POST'
            && $contexto['caminho'] === 'api/configuracoes/tipos-pastagem')->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_recusa_fora_de_pedido_continua_error(): void
    {
        Log::spy();

        report(new DomainException('Recusa fora de pedido'));

        Log::shouldHaveReceived('error')->with('Recusa fora de pedido', Mockery::any())->once();
        Log::shouldNotHaveReceived('info');
    }

    public function test_erro_de_verdade_num_pedido_responde_500_e_grava_error(): void
    {
        Route::get('/api/rota-so-do-teste', fn () => throw new RuntimeException('quebrou de verdade'));
        Log::spy();

        $this->getJson('/api/rota-so-do-teste')->assertStatus(500);

        Log::shouldHaveReceived('error')->with('quebrou de verdade', Mockery::any())->once();
    }
}
