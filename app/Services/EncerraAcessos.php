<?php

namespace App\Services;

use App\Models\Usuario;
use Illuminate\Support\Facades\DB;

/**
 * Tira a conta dos aparelhos: apaga as linhas da tabela de sessões e as chaves de acesso (`personal_access_tokens`).
 * `$sessaoAtual` e `$chaveAtual` ficam (trocar a senha e "sair dos outros aparelhos"); sem eles, tudo cai
 * ("Esqueci minha senha" e o socorro da agência). Devolve quantas sessões e chaves saíram.
 */
class EncerraAcessos
{
    public function dessaConta(Usuario $usuario, ?string $sessaoAtual = null, ?int $chaveAtual = null): int
    {
        $sessoes = DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
            ->where('user_id', $usuario->id)
            ->when($sessaoAtual !== null, fn ($consulta) => $consulta->where('id', '!=', $sessaoAtual))
            ->delete();

        $chaves = $usuario->tokens()
            ->when($chaveAtual !== null, fn ($consulta) => $consulta->where('id', '!=', $chaveAtual))
            ->delete();

        return $sessoes + $chaves;
    }
}
