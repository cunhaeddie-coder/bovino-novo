<?php

namespace Tests\Feature\VerticalEquipe\Apoio;

use App\Models\Convite;
use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Titular;
use App\Models\Usuario;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** Ajudantes dos testes da equipe e do convite (item 5): a fazenda com a dona, o papel, o convite e a recusa igual. */
trait ApoioDaEquipe
{
    protected const MENSAGEM_DO_CONVITE_INVALIDO = 'Este convite não vale mais. Peça um novo a quem convidou você.';

    protected function gente(string $nome, string $email, ?string $genero = null): Usuario
    {
        $usuario = Usuario::create(['nome' => $nome, 'email' => $email, 'senha' => Hash::make('senha-de-'.strtolower(explode(' ', $nome)[0]).'-91'), 'genero' => $genero, 'eh_administrador' => false]);
        $usuario->forceFill(['email_confirmado_em' => now()])->save();

        return $usuario->fresh();
    }

    /** A fazenda de GO com o titular (CPF 529.982.247-25) e a pessoa como dona. */
    protected function fazendaDaDona(Usuario $dona, string $nome = 'Fazenda Boa Esperança', string $estado = 'GO', string $cpf = '52998224725'): Fazenda
    {
        $titular = Titular::firstOrCreate(['documento' => $cpf], ['tipo_documento' => 'cpf']);
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => $estado, 'titular_id' => $titular->id, 'ativo' => true]);
        Papel::create(['usuario_id' => $dona->id, 'fazenda_id' => $fazenda->id, 'papel' => 'dono']);

        return $fazenda;
    }

    protected function papelDe(Usuario $pessoa, Fazenda $fazenda, string $papel): Papel
    {
        return Papel::create(['usuario_id' => $pessoa->id, 'fazenda_id' => $fazenda->id, 'papel' => $papel]);
    }

    /** O papel encerrado direto no banco, como no item 4. */
    protected function encerrar(Papel $papel, string $motivo = 'tirado'): void
    {
        $papel->forceFill(['ativo' => null, 'encerrado_em' => now(), 'motivo_encerramento' => $motivo])->save();
    }

    protected function como(Usuario $pessoa): static
    {
        Sanctum::actingAs($pessoa, ['*']);

        return $this;
    }

    /** O convite gravado direto, com o token escolhido (só o sha256 fica no banco). */
    protected function conviteGravado(Fazenda $fazenda, Usuario $quem, string $email, string $token, array $troca = []): Convite
    {
        return Convite::create($troca + [
            'fazenda_id' => $fazenda->id, 'email' => $email, 'nome' => 'Bruno Costa', 'papel' => 'gerente',
            'convidado_por_id' => $quem->id, 'token_hash' => hash('sha256', $token), 'expira_em' => now()->addDays(7),
        ]);
    }

    protected function tokenNovo(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** A recusa de acesso à fazenda (DA12): a mesma para o gerente, a pessoa de fora, o tirado e a fazenda apagada. */
    protected function assertRecusaUniforme(TestResponse $resposta, string $quem = ''): void
    {
        $resposta->assertStatus(422);
        $this->assertSame(['mensagem' => 'Fazenda não encontrada.', 'codigo' => 'fazenda_nao_encontrada'], $resposta->json(), $quem);
    }
}
