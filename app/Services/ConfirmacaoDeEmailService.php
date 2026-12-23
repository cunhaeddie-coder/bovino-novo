<?php

namespace App\Services;

use App\Mail\ConfirmeSeuEmail;
use App\Mail\EmailTrocado;
use App\Models\LinkDaConta;
use App\Models\Usuario;
use App\Support\CaminhoDoCadastro;
use App\Support\EnderecoDeEmail;
use App\Support\LinkDoSite;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Confirmar o e-mail (DA7): o link serve a dois tipos, `confirmar_email` e `trocar_email`, e nenhum abre sessão (P3).
 * Pedir a confirmação pela conta sai logo depois do commit (e diz se saiu); reenviar sem login sai depois da resposta
 * (`defer`), para a resposta ser a mesma com ou sem conta.
 */
class ConfirmacaoDeEmailService
{
    public const MENSAGEM_OUTRA_CONTA = 'Este e-mail passou a ser usado por outra conta. A troca não foi feita.';

    public function __construct(
        private readonly HistoricoDaConta $historico,
        private readonly LinkDaContaService $links,
    ) {}

    /** @return bool se o e-mail saiu */
    public function pedirPelaConta(Usuario $conta): bool
    {
        if ($conta->email_confirmado_em !== null) {
            throw new DomainException('Este e-mail já está confirmado.');
        }

        return $this->mandarLink($conta);
    }

    /** Sem login: a resposta não depende de a conta existir; o trabalho todo roda depois dela. */
    public function reenviarSemLogin(string $email, ?string $caminho = null): void
    {
        defer(function () use ($email, $caminho) {
            $conta = Usuario::where('email', $email)->whereNull('email_confirmado_em')->first();
            if ($conta !== null) {
                $this->mandarLink($conta, $caminho);
            }
        });
    }

    /** @return array{finalidade: string, email: string} */
    public function confirmar(string $token): array
    {
        $link = $token === '' ? null : LinkDaConta::where('token_hash', hash('sha256', $token))->first();

        return match ($link?->finalidade) {
            'confirmar_email' => $this->confirmarOEmailDaConta($token),
            'trocar_email' => $this->trocarOEmail($token),
            default => throw new DomainException(LinkDaContaService::MENSAGEM_LINK_RUIM),
        };
    }

    private function mandarLink(Usuario $conta, ?string $caminho = null): bool
    {
        $token = $this->links->emitir($conta, 'confirmar_email', (string) $conta->email);

        try {
            Mail::to($conta->email)->send(new ConfirmeSeuEmail($conta, LinkDoSite::para(CaminhoDoCadastro::doLinkDeConfirmacao($caminho), $token)));

            return true;
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail ConfirmeSeuEmail: '.$erro->getMessage());

            return false;
        }
    }

    /** @return array{finalidade: string, email: string} */
    private function confirmarOEmailDaConta(string $token): array
    {
        $email = DB::transaction(function () use ($token) {
            $link = $this->links->consumir($token, 'confirmar_email');
            $conta = Usuario::lockForUpdate()->findOrFail($link->usuario_id);

            // O link é de um endereço que a conta já deixou: não vale para o de hoje.
            if ($conta->email !== $link->email_destino) {
                throw new DomainException(LinkDaContaService::MENSAGEM_LINK_RUIM);
            }

            if ($conta->email_confirmado_em === null) {
                $conta->forceFill(['email_confirmado_em' => now()])->save();
                $this->historico->registrar($conta, $conta, 'email_confirmado', ['email' => $conta->email]);
            }

            return $conta->email;
        });

        return ['finalidade' => 'confirmar_email', 'email' => $email];
    }

    /** @return array{finalidade: string, email: string} */
    private function trocarOEmail(string $token): array
    {
        // `null` = outra conta pegou o endereço; a recusa sai depois do commit, para o link ficar gasto.
        $resultado = DB::transaction(function () use ($token) {
            $link = $this->links->consumir($token, 'trocar_email');
            $conta = Usuario::lockForUpdate()->findOrFail($link->usuario_id);
            $novo = (string) $link->email_destino;

            if (EnderecoDeEmail::normalizar($novo) === null || Usuario::where('email', $novo)->where('id', '!=', $conta->id)->exists()) {
                return null;
            }

            $antes = (string) $conta->email;
            try {
                $conta->forceFill(['email' => $novo, 'email_confirmado_em' => now()])->save();
            } catch (QueryException $erro) {
                // A UNIQUE segura a corrida de duas contas confirmando o mesmo endereço (C3).
                if ($erro->getCode() === '23000') {
                    return null;
                }
                throw $erro;
            }

            LinkDaConta::where('usuario_id', $conta->id)->whereIn('finalidade', ['trocar_email', 'confirmar_email'])
                ->whereNull('usado_em')->whereNull('invalidado_em')->update(['invalidado_em' => now()]);
            $this->historico->registrar($conta, $conta, 'email_trocado', ['antes' => $antes, 'depois' => $novo]);

            return ['conta' => $conta, 'antes' => $antes, 'depois' => $novo];
        });

        if ($resultado === null) {
            throw new DomainException(self::MENSAGEM_OUTRA_CONTA);
        }

        try {
            Mail::to($resultado['antes'])->send(new EmailTrocado($resultado['conta'], $resultado['depois'], now()));
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail EmailTrocado: '.$erro->getMessage());
        }

        return ['finalidade' => 'trocar_email', 'email' => $resultado['depois']];
    }
}
