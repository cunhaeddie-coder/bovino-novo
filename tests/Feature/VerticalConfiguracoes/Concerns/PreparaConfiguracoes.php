<?php

namespace Tests\Feature\VerticalConfiguracoes\Concerns;

use App\Models\Fazenda;
use App\Models\Papel;
use App\Models\Usuario;
use App\Services\AuthService;

/**
 * Preparo comum dos testes das Configurações da fazenda (DAp4): duas fazendas,
 * cada uma com o seu dono e o seu token.
 */
trait PreparaConfiguracoes
{
    private int $fazenda;

    private int $usuario;

    private string $token;

    private int $outraFazenda;

    private int $outroUsuario;

    private string $outroToken;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->fazenda, $this->usuario, $this->token] = $this->fazendaComDono('Fazenda Boa Esperança', 'ana@boaesperanca.com', 'Ana Ribeiro');
        [$this->outraFazenda, $this->outroUsuario, $this->outroToken] = $this->fazendaComDono('Sítio Rio Claro', 'carlos@rioclaro.com', 'Carlos Menezes');
    }

    /** @return array{0:int,1:int,2:string} fazenda, usuário, token */
    private function fazendaComDono(string $nome, string $email, string $dono): array
    {
        $fazenda = Fazenda::create(['nome' => $nome, 'estado' => 'MT'])->id;
        $usuario = app(AuthService::class)->registrar($dono, $email, null, 'senha123');
        Papel::create(['usuario_id' => $usuario->id, 'fazenda_id' => $fazenda, 'papel' => 'dono']);
        $token = Usuario::where('email', $email)->firstOrFail()->createToken('teste')->plainTextToken;

        return [$fazenda, $usuario->id, $token];
    }

    private function como(string $token): self
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function dono(): self
    {
        return $this->como($this->token);
    }

    private function salvar(array $campos, string $chave, ?int $fazenda = null, ?string $token = null)
    {
        return $this->como($token ?? $this->token)->putJson('/api/configuracoes/pastagem', array_merge(
            ['fazenda_id' => $fazenda ?? $this->fazenda, 'chave_idempotencia' => $chave],
            $campos
        ));
    }

    private function ler(?int $fazenda = null, ?string $token = null)
    {
        return $this->como($token ?? $this->token)->getJson('/api/configuracoes?fazenda_id='.($fazenda ?? $this->fazenda));
    }
}
