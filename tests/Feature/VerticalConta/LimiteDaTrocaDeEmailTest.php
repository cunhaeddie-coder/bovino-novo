<?php

namespace Tests\Feature\VerticalConta;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

// A troca de e-mail tem limite por conta: 5 pedidos por hora, com ou sem sucesso. Sem ele, uma conta logada
// descobriria sem fim quais endereços têm conta, pela resposta "Este e-mail já é usado por outra conta".
class LimiteDaTrocaDeEmailTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SENHA = 'senha-da-ana-7';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_o_sexto_pedido_na_hora_e_recusado_e_o_limite_e_de_cada_conta(): void
    {
        $ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', self::SENHA);
        $bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
        foreach (['carla', 'davi', 'elisa', 'fabio'] as $nome) {
            $this->pessoa(ucfirst($nome), "{$nome}@exemplo.test");
        }

        // Os 5 primeiros passam pela regra (4 endereços que já têm conta e um livre): nenhum é barrado pelo limite.
        Sanctum::actingAs($ana, ['*']);
        foreach (['carla', 'davi', 'elisa', 'fabio'] as $nome) {
            $this->postJson('/api/conta/email', ['email_novo' => "{$nome}@exemplo.test", 'senha_atual' => self::SENHA])
                ->assertStatus(422)->assertJsonPath('mensagem', 'Este e-mail já é usado por outra conta.');
        }
        $this->postJson('/api/conta/email', ['email_novo' => 'ana.lima@exemplo.test', 'senha_atual' => self::SENHA])->assertOk();

        // O sexto, mesmo para um endereço livre, é recusado pelo limite e não manda e-mail.
        Mail::fake();
        $this->postJson('/api/conta/email', ['email_novo' => 'ana.nova@exemplo.test', 'senha_atual' => self::SENHA])
            ->assertStatus(429)->assertJsonPath('mensagem', 'Muitos pedidos de troca de e-mail. Espere 1 hora.');
        Mail::assertNothingOutgoing();

        // Outra conta tem o próprio limite.
        Sanctum::actingAs($bia, ['*']);
        $this->postJson('/api/conta/email', ['email_novo' => 'bia.nova@exemplo.test', 'senha_atual' => 'senha-da-bia-9'])->assertOk();
    }
}
