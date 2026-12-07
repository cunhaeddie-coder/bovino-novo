<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * DA5: 10 senhas erradas no mesmo e-mail travam por 15 minutos, com ou sem conta (a chave é o e-mail em minúsculas).
 * Antes de conferir a senha, a tentativa é reservada de forma atômica; acima do limite, recusa sem conferir a senha.
 * Senha certa devolve a reserva, mas não zera a trava. Quem zera é `limpar` (nova senha pelo link, comando de socorro).
 */
class TravaDeEntrada
{
    public const MENSAGEM = 'Muitas tentativas com este e-mail. Espere 15 minutos ou use "Esqueci minha senha".';

    /** Reserva a tentativa; acima do limite, interrompe com 429. */
    public function reservar(string $email): void
    {
        $tentativas = RateLimiter::increment($this->chave($email), $this->segundos());

        if ($tentativas > $this->limite()) {
            throw new HttpResponseException(response()->json(['mensagem' => self::MENSAGEM], 429, [
                'Retry-After' => max(1, RateLimiter::availableIn($this->chave($email))),
            ]));
        }
    }

    /** Senha certa: devolve a tentativa reservada. */
    public function devolver(string $email): void
    {
        RateLimiter::decrement($this->chave($email));
    }

    public function limpar(string $email): void
    {
        RateLimiter::clear($this->chave($email));
    }

    private function chave(string $email): string
    {
        return 'trava-entrada:'.sha1(mb_strtolower(trim($email)));
    }

    private function limite(): int
    {
        return (int) config('bovino.entrar.trava_tentativas');
    }

    private function segundos(): int
    {
        return (int) config('bovino.entrar.trava_minutos') * 60;
    }
}
