<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

// DA5 (etapa 3): toda senha que a pessoa escolhe. Mínimo de 8 caracteres e,
// se ligado em config('bovino.senha.conferir_vazamento'), recusa senha que
// aparece em vazamentos (só a faixa de 5 letras do hash sai do servidor; com
// o serviço fora do ar, a senha passa).
class SenhaNova implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $regra = Password::min((int) config('bovino.senha.minimo', 8));
        if (config('bovino.senha.conferir_vazamento')) {
            $regra = $regra->uncompromised();
        }

        $validador = validator([$attribute => $value], [$attribute => $regra]);
        if ($validador->fails()) {
            foreach ($validador->errors()->get($attribute) as $mensagem) {
                $fail($mensagem);
            }
        }
    }
}
