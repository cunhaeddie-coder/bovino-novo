<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\SenhaAlterada;
use App\Models\EventoConta;
use App\Models\Usuario;
use App\Services\TravaDeEntrada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * conta:redefinir-senha (DA7): o socorro da agência. Senha provisória de 16 caracteres, mostrada uma vez.
 */
class RedefinirSenhaComandoTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private Usuario $ana;

    private Usuario $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->ana = $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', 'senha-antiga-1');
        $this->bia = $this->pessoa('Bia Campos', 'bia.campos@exemplo.test', 'senha-da-bia-9');
    }

    /** @return array{0: int, 1: string} o código de saída e o que o comando escreveu */
    private function rodar(string $email): array
    {
        $codigo = Artisan::call('conta:redefinir-senha', ['email' => $email]);

        return [$codigo, Artisan::output()];
    }

    private function provisoria(string $saida): string
    {
        $this->assertSame(1, preg_match('/Senha provisória: (\S{16})(\s|$)/u', $saida, $achou), 'a saída deve trazer a senha de 16 caracteres');

        return $achou[1];
    }

    public function test_mostra_a_senha_uma_vez_e_ela_vale(): void
    {
        [$codigo, $saida] = $this->rodar('ana.ribeiro@exemplo.test');

        $this->assertSame(0, $codigo);
        $senha = $this->provisoria($saida);
        $this->assertSame(1, substr_count($saida, $senha), 'a senha aparece uma vez só');
        $ana = $this->ana->fresh();
        $this->assertTrue(Hash::check($senha, $ana->senha));
        $this->assertFalse(Hash::check('senha-antiga-1', $ana->senha));
        $this->assertTrue(Hash::check('senha-da-bia-9', $this->bia->fresh()->senha));

        [, $saida2] = $this->rodar('ana.ribeiro@exemplo.test');
        $this->assertNotSame($senha, $this->provisoria($saida2), 'cada vez uma senha nova');
    }

    public function test_derruba_sessoes_e_chaves_so_da_conta_e_zera_a_trava(): void
    {
        $this->ana->createToken('celular');
        $this->bia->createToken('da-bia');
        DB::table('sessions')->insert(['id' => 'sessao-ana', 'user_id' => $this->ana->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        DB::table('sessions')->insert(['id' => 'sessao-bia', 'user_id' => $this->bia->id, 'ip_address' => '10.0.0.2', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
        $trava = app(TravaDeEntrada::class);
        for ($i = 0; $i < 10; $i++) {
            $trava->reservar('ana.ribeiro@exemplo.test');
        }

        [, $saida] = $this->rodar('Ana.Ribeiro@Exemplo.test');

        $this->assertSame(0, $this->ana->tokens()->count());
        $this->assertSame(1, $this->bia->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->ana->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->bia->id)->count());
        // Sem a trava, a senha provisória entra.
        $this->withHeader('Origin', self::SITE)
            ->postJson('/api/auth/login', ['identificador' => 'ana.ribeiro@exemplo.test', 'senha' => $this->provisoria($saida)])
            ->assertOk();
    }

    public function test_grava_o_evento_sem_autor_e_sem_a_senha_e_avisa_por_email(): void
    {
        [, $saida] = $this->rodar('ana.ribeiro@exemplo.test');
        $senha = $this->provisoria($saida);

        $evento = EventoConta::sole();
        $this->assertSame('senha_redefinida_pela_agencia', $evento->tipo);
        $this->assertSame($this->ana->id, $evento->usuario_id);
        $this->assertNull($evento->autor_id);
        $this->assertNull($evento->dados);
        $this->assertStringNotContainsString($senha, json_encode($evento->getAttributes()));

        Mail::assertSent(SenhaAlterada::class, 1);
        Mail::assertSent(SenhaAlterada::class, function (SenhaAlterada $mail) {
            $mail->assertSeeInText('A troca foi feita pela equipe Bovino.');

            return $mail->hasTo('ana.ribeiro@exemplo.test');
        });
    }

    public function test_conta_inexistente_ou_sem_email_falha_sem_mudar_nada(): void
    {
        foreach (['ninguem@exemplo.test', '65999990000', ''] as $email) {
            [$codigo, $saida] = $this->rodar($email);

            $this->assertSame(1, $codigo);
            $this->assertStringContainsString('Nenhuma conta com o e-mail', $saida);
            $this->assertStringNotContainsString('Senha provisória', $saida);
        }

        $this->assertSame(0, EventoConta::count());
        Mail::assertNothingSent();
        $this->assertTrue(Hash::check('senha-antiga-1', $this->ana->fresh()->senha));
    }
}
