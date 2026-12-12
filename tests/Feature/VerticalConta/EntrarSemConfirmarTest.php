<?php

namespace Tests\Feature\VerticalConta;

use App\Models\Fazenda;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Jornadas\Apoio\Efeitos;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * DA9: "Conta não confirmada pode entrar, mas não cria fazenda (DA10)". Cadastra pela rota, não confirma o e-mail,
 * entra por `/api/auth/login` e confere que a sessão abre; criar a fazenda é recusado até o e-mail ser confirmado.
 */
class EntrarSemConfirmarTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const SENHA = 'Capim-Santo-47';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // O driver `database` como na homologação: o `comoSite($cookies)` esquece o driver `array` e perderia a sessão aberta.
        config(['session.driver' => 'database', 'sanctum.stateful' => ['homolog.bovino.agr.br']]);
    }

    public function test_conta_recem_cadastrada_sem_confirmar_entra_mas_nao_cria_fazenda(): void
    {
        $this->postJson('/api/auth/registrar', [
            'nome' => 'Marta Queiroz', 'genero' => 'feminino', 'email' => 'marta.queiroz@exemplo.test', 'senha' => self::SENHA,
            'senha_confirmacao' => self::SENHA, 'termos_versao' => (string) config('bovino.termos.versao'),
        ])->assertStatus(202);
        $marta = Usuario::where('email', 'marta.queiroz@exemplo.test')->sole();
        $this->assertNull($marta->email_confirmado_em, 'o e-mail não foi confirmado');

        $cookies = $this->entrarPeloSite('marta.queiroz@exemplo.test', self::SENHA);
        $this->comoSite($cookies)->getJson('/api/auth/eu')->assertOk()->assertJsonPath('usuario.email', 'marta.queiroz@exemplo.test');

        $efeitos = Efeitos::de(fn () => $this->comoSite($cookies)->postJson('/api/fazendas', [
            'nome' => 'Fazenda Boa Vista', 'estado' => 'GO', 'documento' => '52998224725', 'chave_idempotencia' => 'chave-marta-1',
        ]));
        $efeitos->nadaNovo('criar fazenda sem confirmar');
        $efeitos->retorno->assertStatus(422)->assertJsonPath('mensagem', 'Confirme o seu e-mail para criar a fazenda.');
        $this->assertSame(0, Fazenda::count());

        // Controle: confirmado o e-mail, a mesma sessão cria a fazenda.
        $marta->forceFill(['email_confirmado_em' => now()])->save();
        $this->comoSite($cookies)->postJson('/api/fazendas', [
            'nome' => 'Fazenda Boa Vista', 'estado' => 'GO', 'documento' => '52998224725', 'chave_idempotencia' => 'chave-marta-1',
        ])->assertCreated();
    }
}
