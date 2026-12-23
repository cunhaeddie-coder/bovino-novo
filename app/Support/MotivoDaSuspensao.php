<?php

namespace App\Support;

/** Os três motivos de uma suspensão (SV1, DQ13-R): a lista é fechada e o texto é o que a pessoa lê. */
final class MotivoDaSuspensao
{
    public const USO_DO_DOCUMENTO = 'uso_do_documento';

    public const EMBARGO_IBAMA = 'embargo_ibama';

    public const INFORMACAO_FALSA = 'informacao_falsa';

    /** @var array<string, string> */
    public const TEXTOS = [
        self::USO_DO_DOCUMENTO => 'denúncia de uso do documento por outra pessoa',
        self::EMBARGO_IBAMA => 'embargo do IBAMA',
        self::INFORMACAO_FALSA => 'informação falsa na declaração',
    ];

    public static function valido(string $motivo): bool
    {
        return array_key_exists($motivo, self::TEXTOS);
    }

    public static function texto(string $motivo): string
    {
        return self::TEXTOS[$motivo];
    }
}
