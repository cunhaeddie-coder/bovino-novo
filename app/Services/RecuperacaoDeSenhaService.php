<?php

namespace App\Services;

use App\Mail\NovaSenha;
use App\Mail\SenhaAlterada;
use App\Models\Usuario;
use App\Rules\SenhaNova;
use App\Support\LinkDoSite;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * "Esqueci minha senha" (DA7). O pedido responde igual com ou sem conta: o trabalho todo (achar a conta, emitir o
 * link, enviar) roda depois da resposta (`defer`), e uma falha vai para o registro sem mudar a tela.
 * A senha nova derruba todas as sessões e chaves, zera a trava de entrada e não abre sessão (P3).
 */
class RecuperacaoDeSenhaService
{
    public function __construct(
        private readonly HistoricoDaConta $historico,
        private readonly LinkDaContaService $links,
        private readonly EncerraAcessos $acessos,
        private readonly TravaDeEntrada $trava,
    ) {}

    public function esqueci(string $email): void
    {
        defer(function () use ($email) {
            try {
                $conta = Usuario::where('email', $email)->first();
                if ($conta === null) {
                    return;
                }

                $token = $this->links->emitir($conta, 'redefinir_senha', (string) $conta->email);
                Mail::to($conta->email)->send(new NovaSenha($conta, LinkDoSite::para('/nova-senha', $token)));
            } catch (Throwable $erro) {
                Log::warning('Falha no "Esqueci minha senha": '.$erro->getMessage());
            }
        });
    }

    public function redefinir(string $token, string $nova, string $confirmacao): void
    {
        // A senha é conferida ANTES de gastar o link: senha fraca recusa e o link continua valendo.
        if ($nova !== $confirmacao) {
            throw new DomainException('A confirmação não confere.');
        }
        if (($erro = SenhaNova::erro($nova)) !== null) {
            throw new DomainException($erro);
        }

        $conta = DB::transaction(function () use ($token, $nova) {
            $link = $this->links->consumir($token, 'redefinir_senha');
            $conta = Usuario::lockForUpdate()->findOrFail($link->usuario_id);

            // O link foi para um endereço que a conta já deixou: não vale para a conta de hoje.
            if ($conta->email !== $link->email_destino) {
                throw new DomainException(LinkDaContaService::MENSAGEM_LINK_RUIM);
            }

            $conta->forceFill(['senha' => Hash::make($nova)]);
            $confirmou = $conta->email_confirmado_em === null;
            if ($confirmou) {
                // Quem recebeu o link prova que é dono do endereço.
                $conta->email_confirmado_em = now();
            }
            $conta->save();

            $this->acessos->dessaConta($conta);
            if ($confirmou) {
                $this->historico->registrar($conta, $conta, 'email_confirmado', ['email' => $conta->email]);
            }
            $this->historico->registrar($conta, $conta, 'senha_redefinida');

            return $conta;
        });

        $this->trava->limpar((string) $conta->email);

        try {
            Mail::to($conta->email)->send(new SenhaAlterada($conta, now()));
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail SenhaAlterada: '.$erro->getMessage());
        }
    }
}
