<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

// DA5 (etapa 3): toda senha que a pessoa escolhe. Mínimo de 8 caracteres e,
// se ligado em config('bovino.senha.conferir_vazamento'), recusa senha que
// aparece em vazamentos (só a faixa de 5 letras do hash sai do servidor; com
// o serviço fora do ar, a senha passa). As recusas já vêm no texto da tela (DA6).
class SenhaNova implements ValidationRule
{
    /** A primeira recusa da senha, no texto que a tela mostra, ou null se a senha serve. */
    public static function erro(string $senha, bool $conferirVazamento = true): ?string
    {
        $minimo = (int) config('bovino.senha.minimo', 8);

        if (mb_strlen($senha) < $minimo) {
            return "A senha precisa ter pelo menos {$minimo} caracteres.";
        }

        if ($conferirVazamento && config('bovino.senha.conferir_vazamento')) {
            $vazada = validator(['senha' => $senha], ['senha' => Password::min($minimo)->uncompromised()])->fails();
            if ($vazada) {
                return 'Esta senha apareceu num vazamento conhecido na internet. Escolha outra.';
            }
        }

        return null;
    }

    /** `$conferirVazamento` falso deixa só a conferência barata (o tamanho): a do serviço de fora vem depois (DA5c). */
    public function __construct(private readonly bool $conferirVazamento = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $erro = self::erro((string) $value, $this->conferirVazamento);
        if ($erro !== null) {
            $fail($erro);
        }
    }
}
