<?php

namespace App\Services;

use App\Models\LinkDaConta;
use App\Models\Usuario;
use DomainException;
use Illuminate\Support\Facades\DB;

// DA4 (etapa 3): links de uso único da conta. O token em claro só existe na
// mão de quem emite (vai no e-mail); no banco fica o sha256.
class LinkDaContaService
{
    public const MENSAGEM_LINK_RUIM = 'Este link não vale mais. Peça um novo.';

    private const HORAS = [
        'confirmar_email' => 'confirmar_email_horas',
        'redefinir_senha' => 'nova_senha_horas',
        'trocar_email' => 'troca_email_horas',
    ];

    /** Emite um link novo e invalida os anteriores, ainda não usados, da mesma conta e finalidade. */
    public function emitir(Usuario $usuario, string $finalidade, string $emailDestino): string
    {
        $chave = self::HORAS[$finalidade] ?? throw new DomainException("Finalidade de link desconhecida: {$finalidade}.");
        $token = bin2hex(random_bytes(32));

        DB::transaction(function () use ($usuario, $finalidade, $emailDestino, $token, $chave) {
            LinkDaConta::where('usuario_id', $usuario->id)
                ->where('finalidade', $finalidade)
                ->whereNull('usado_em')
                ->whereNull('invalidado_em')
                ->update(['invalidado_em' => now()]);

            LinkDaConta::create([
                'usuario_id' => $usuario->id,
                'finalidade' => $finalidade,
                'email_destino' => $emailDestino,
                'token_hash' => hash('sha256', $token),
                'expira_em' => now()->addHours((int) config("bovino.links.{$chave}")),
            ]);
        });

        return $token;
    }

    /** Gasta o link com um UPDATE condicional: dois usos ao mesmo tempo, só um vale. */
    public function consumir(string $token, string $finalidade): LinkDaConta
    {
        if ($token === '') {
            throw new DomainException(self::MENSAGEM_LINK_RUIM);
        }

        $hash = hash('sha256', $token);
        $agora = now();

        $gastos = LinkDaConta::where('token_hash', $hash)
            ->where('finalidade', $finalidade)
            ->whereNull('usado_em')
            ->whereNull('invalidado_em')
            ->where('expira_em', '>', $agora)
            ->update(['usado_em' => $agora]);

        if ($gastos !== 1) {
            throw new DomainException(self::MENSAGEM_LINK_RUIM);
        }

        return LinkDaConta::where('token_hash', $hash)->firstOrFail();
    }
}
