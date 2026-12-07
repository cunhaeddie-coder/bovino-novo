<?php

namespace App\Services;

use App\Models\EventoConta;
use App\Models\Usuario;

// DA3 (etapa 3): grava o que aconteceu com a conta. Autor nulo = a agência.
// O endereço e o navegador vêm da requisição, quando houver. Chamar dentro da
// transação da ação. Nunca passar senha nem link em $dados.
class HistoricoDaConta
{
    public function registrar(Usuario $conta, ?Usuario $autor, string $tipo, array $dados = []): EventoConta
    {
        $requisicao = request();

        return EventoConta::create([
            'usuario_id' => $conta->id,
            'autor_id' => $autor?->id,
            'tipo' => $tipo,
            'dados' => $dados === [] ? null : $dados,
            'ip' => $requisicao?->ip(),
            'user_agent' => $requisicao?->userAgent() === null ? null : mb_substr($requisicao->userAgent(), 0, 255),
        ]);
    }
}
