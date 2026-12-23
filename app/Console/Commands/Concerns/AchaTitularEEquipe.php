<?php

namespace App\Console\Commands\Concerns;

use App\Models\Titular;
use App\Models\Usuario;
use App\Services\SuspensaoDaVerificacao;
use DomainException;

/** O `{titular}` e o `--por` dos comandos `verificacoes:*`. */
trait AchaTitularEEquipe
{
    // 11 ou 14 dígitos é o CPF ou o CNPJ (com ou sem pontuação); o resto, o número do titular.
    private function titularPedido(): Titular
    {
        $pedido = trim((string) $this->argument('titular'));
        $limpo = str_replace(['.', '-', '/'], '', $pedido);
        $titular = null;
        if (ctype_digit($limpo)) {
            $titular = in_array(strlen($limpo), [11, 14], true)
                ? Titular::where('documento', $limpo)->first()
                : Titular::find((int) $limpo);
        }

        return $titular ?? throw new DomainException("Titular não encontrado: {$pedido}.");
    }

    private function contaDaEquipe(): int
    {
        $email = mb_strtolower(trim((string) $this->option('por')));
        if ($email === '') {
            throw new DomainException('Informe --por com o e-mail de uma conta da equipe Bovino.');
        }
        $id = Usuario::where('email', $email)->where('eh_administrador', true)->value('id');

        return $id !== null ? (int) $id : throw new DomainException(SuspensaoDaVerificacao::SO_A_EQUIPE);
    }
}
