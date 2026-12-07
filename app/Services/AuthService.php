<?php

namespace App\Services;

use App\Models\Usuario;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * O núcleo do Vertical 33 (Autenticação — Gestor/Produtor), nascido de
 * VERTICAL-AUTENTICACAO.md, traduzindo SCHEMA-CONTRATO-AUTENTICACAO.md pra
 * código real. Usuario é o próprio Authenticatable (sem model de
 * credenciais separado) — este Service só decide como uma requisição HTTP
 * chega a saber qual Usuario está falando; a autorização por Fazenda
 * (INV-029, garantirRelacaoComFazenda) continua inteiramente nos 32
 * Services de domínio, sem nenhuma mudança.
 */
class AuthService
{
    public function __construct(private readonly TravaDeEntrada $trava) {}

    public function registrar(string $nome, ?string $email, ?string $celular, string $senha): Usuario
    {
        if (trim($nome) === '') {
            throw new DomainException('Usuario exige nome.');
        }

        if (($email === null || trim($email) === '') && ($celular === null || trim($celular) === '')) {
            throw new DomainException('Cadastro exige pelo menos um entre email e celular.');
        }

        if (trim($senha) === '') {
            throw new DomainException('Cadastro exige senha.');
        }

        try {
            return Usuario::create([
                'nome' => $nome,
                'email' => $email,
                'celular' => $celular,
                'senha' => Hash::make($senha),
                'eh_administrador' => false,
            ]);
        } catch (QueryException $e) {
            if ($this->violacaoDeUnicidade($e)) {
                throw new DomainException('E-mail ou celular já cadastrado.');
            }
            throw $e;
        }
    }

    /**
     * DA5: só e-mail. Sem `@` ou sem conta, a senha é conferida contra um hash fixo (tempo parecido) e a resposta
     * é a mesma da senha errada.
     */
    public function login(string $identificador, string $senha): Usuario
    {
        $email = mb_strtolower(trim($identificador));

        $this->trava->reservar($email);

        $usuario = str_contains($email, '@') ? Usuario::where('email', $email)->first() : null;
        $hash = $usuario?->senha ?? self::hashFixo();
        $confere = Hash::check($senha, $hash);

        // Mensagem genérica de propósito — nunca revela se o e-mail existe
        // (SCHEMA-CONTRATO-AUTENTICACAO.md §4).
        if (! $usuario || $usuario->senha === null || ! $confere) {
            throw new DomainException('Credenciais inválidas.');
        }

        $this->trava->devolver($email);

        return $usuario;
    }

    private static function hashFixo(): string
    {
        // No cache (não em static): no PHP-FPM a static some a cada pedido e o e-mail sem conta gastaria dois bcrypt.
        return Cache::rememberForever('entrar:hash-fixo', fn () => Hash::make('hash-fixo-para-email-sem-conta'));
    }

    public function logout(Usuario $usuario): void
    {
        $token = $usuario->currentAccessToken();

        // Na sessão em cookie o "token" é transitório (sem linha no banco).
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    private function violacaoDeUnicidade(QueryException $e): bool
    {
        return $e->getCode() === '23000';
    }
}
