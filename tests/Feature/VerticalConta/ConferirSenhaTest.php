<?php

namespace Tests\Feature\VerticalConta;

use App\Mail\NovaSenha;
use App\Models\Usuario;
use App\Rules\SenhaNova;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\VerticalConta\Apoio\AjudaDaConta;
use Tests\TestCase;

/**
 * DA5d (etapa 3, item 3): a frase da senha recusada, a recusa que não gasta o `criar-conta` e o limite
 * `conferir-senha` (10 conferências a cada 15 minutos por endereço) nas três telas de senha nova.
 */
class ConferirSenhaTest extends TestCase
{
    use AjudaDaConta, RefreshDatabase;

    private const FRASE = 'Essa senha é muito comum e fácil de adivinhar. Crie uma senha mais forte.';

    private const LIMITE = 'Muitas senhas recusadas seguidas. Tente de novo em 15 minutos.';

    private const VAZADAS = ['12345678', '12345678*', 'Cavalo-Azul-77', 'Girassol-Raro-93', 'Palmeira-Alta-12'];

    private const BOA = 'Capim-Santo-47';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['sanctum.stateful' => ['homolog.bovino.agr.br'], 'bovino.senha.conferir_vazamento' => true]);
        // O serviço responde com a cauda do hash de cada senha vazada; a senha boa nunca aparece.
        $corpo = collect(self::VAZADAS)->map(fn ($s) => substr(strtoupper(sha1($s)), 5).':4321')->implode("\r\n");
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response($corpo, 200)]);
    }

    private function cadastrar(string $senha, string $email = 'dora.nogueira@exemplo.test', string $ip = '198.51.100.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/registrar', [
            'nome' => 'Dora Nogueira', 'genero' => 'feminino', 'email' => $email, 'senha' => $senha,
            'senha_confirmacao' => $senha, 'termos_versao' => (string) config('bovino.termos.versao'),
        ]);
    }

    private function trocar(string $senha, string $ip = '198.51.100.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/conta/senha', [
            'senha_atual' => 'senha-antiga-1', 'senha_nova' => $senha, 'senha_nova_confirmacao' => $senha,
        ]);
    }

    private function redefinir(string $token, string $senha, string $ip = '198.51.100.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/redefinir-senha', [
            'token' => $token, 'senha_nova' => $senha, 'senha_nova_confirmacao' => $senha,
        ]);
    }

    private function linkDeRedefinicao(): string
    {
        $ana = $this->ana();
        $this->postJson('/api/auth/esqueci-senha', ['email' => $ana->email])->assertStatus(202);

        return $this->tokenDoEmail(NovaSenha::class, $ana->email);
    }

    private function entrarComoAna(): void
    {
        Sanctum::actingAs($this->ana(), ['*']);
    }

    private function ana(): Usuario
    {
        return Usuario::where('email', 'ana.ribeiro@exemplo.test')->first()
            ?? $this->pessoa('Ana Ribeiro', 'ana.ribeiro@exemplo.test', 'senha-antiga-1');
    }

    public function test_a_frase_nova_vale_nas_tres_telas(): void
    {
        $this->cadastrar('12345678')->assertStatus(422)->assertJsonValidationErrors('senha')
            ->assertJsonPath('errors.senha.0', self::FRASE);

        $token = $this->linkDeRedefinicao();
        $this->redefinir($token, '12345678*')->assertStatus(422)->assertJsonPath('mensagem', self::FRASE);

        $this->entrarComoAna();
        $this->trocar('12345678')->assertStatus(422)->assertJsonPath('mensagem', self::FRASE);
    }

    public function test_a_senha_recusada_no_cadastro_nao_gasta_o_limite_de_criar_conta(): void
    {
        $email = 'valdo.teixeira@exemplo.test';

        foreach (['12345678', '12345678*', 'Cavalo-Azul-77'] as $vazada) {
            $this->cadastrar($vazada, $email)->assertStatus(422)->assertJsonPath('errors.senha.0', self::FRASE);
        }

        $this->cadastrar(self::BOA, $email)->assertStatus(202);
        $this->assertSame(1, Usuario::where('email', $email)->count());
    }

    public function test_a_11a_conferencia_do_mesmo_endereco_nao_chama_o_servico_no_cadastro(): void
    {
        foreach (range(1, 10) as $n) {
            $this->cadastrar('12345678', "pessoa{$n}@exemplo.test")->assertStatus(422)->assertJsonPath('errors.senha.0', self::FRASE);
        }
        Http::assertSentCount(10);

        $this->cadastrar('12345678', 'pessoa11@exemplo.test')->assertStatus(422)->assertJsonPath('errors.senha.0', self::LIMITE);
        $this->cadastrar(self::BOA, 'pessoa12@exemplo.test')->assertStatus(422)->assertJsonPath('errors.senha.0', self::LIMITE);
        Http::assertSentCount(10);
        $this->assertSame(0, Usuario::count());
    }

    public function test_a_11a_conferencia_nao_chama_o_servico_na_troca_de_senha(): void
    {
        $this->entrarComoAna();

        foreach (range(1, 10) as $n) {
            $this->trocar('12345678')->assertStatus(422)->assertJsonPath('mensagem', self::FRASE);
        }
        Http::assertSentCount(10);

        $this->trocar('12345678')->assertStatus(422)->assertExactJson(['mensagem' => self::LIMITE]);
        Http::assertSentCount(10);
    }

    public function test_a_11a_conferencia_nao_chama_o_servico_na_senha_nova_do_esqueci(): void
    {
        $token = $this->linkDeRedefinicao();

        foreach (range(1, 10) as $n) {
            $this->redefinir($token, '12345678')->assertStatus(422)->assertJsonPath('mensagem', self::FRASE);
        }
        Http::assertSentCount(10);

        $this->redefinir($token, '12345678')->assertStatus(422)->assertExactJson(['mensagem' => self::LIMITE]);
        Http::assertSentCount(10);
    }

    public function test_a_contagem_e_uma_so_para_as_tres_telas_e_conta_tambem_a_senha_boa(): void
    {
        $token = $this->linkDeRedefinicao();

        foreach (range(1, 4) as $n) {
            $this->cadastrar('12345678', "pessoa{$n}@exemplo.test")->assertStatus(422);
        }
        foreach (range(1, 3) as $n) {
            $this->redefinir($token, 'Girassol-Raro-93')->assertStatus(422)->assertJsonPath('mensagem', self::FRASE);
        }
        // A senha boa também é uma conferência (3 restantes: 8, 9 e 10).
        foreach (range(1, 3) as $n) {
            $this->assertNull(SenhaNova::erro(self::BOA));
        }
        Http::assertSentCount(10);

        $this->entrarComoAna();
        $this->trocar('12345678')->assertStatus(422)->assertExactJson(['mensagem' => self::LIMITE]);
        Http::assertSentCount(10);
    }

    public function test_outro_endereco_ainda_confere(): void
    {
        foreach (range(1, 11) as $n) {
            $this->cadastrar('12345678', "pessoa{$n}@exemplo.test")->assertStatus(422);
        }
        Http::assertSentCount(10);

        $this->cadastrar('12345678', 'pessoa12@exemplo.test', '203.0.113.7')->assertStatus(422)->assertJsonPath('errors.senha.0', self::FRASE);
        Http::assertSentCount(11);
    }

    public function test_a_senha_curta_nao_conta_no_limite(): void
    {
        foreach (range(1, 12) as $n) {
            $this->cadastrar('curta7!', "pessoa{$n}@exemplo.test")->assertStatus(422)->assertJsonPath('errors.senha.0', 'A senha precisa ter pelo menos 8 caracteres.');
        }
        Http::assertSentCount(0);

        $this->cadastrar('12345678', 'outra@exemplo.test')->assertStatus(422)->assertJsonPath('errors.senha.0', self::FRASE);
        Http::assertSentCount(1);
    }
}
