<?php

namespace App\Mail;

use App\Models\Usuario;
use App\Support\LinkDoSite;
use Illuminate\Mail\Mailables\Content;

/**
 * DA11 (P1): vai a quem recebeu um cadastro com um e-mail que já tem conta. Dois botões: "Entrar" e
 * "Esqueci minha senha". O `link` do molde da conta é o do "Entrar"; o outro vai em `linkSenha`.
 */
class JaTemConta extends EmailDaConta
{
    public string $linkSenha;

    public function __construct(Usuario $usuario)
    {
        parent::__construct(
            'Você já tem conta no Bovino',
            [
                'Olá, '.self::primeiroNome($usuario).'. Alguém tentou criar uma conta no Bovino com este e-mail, mas ele já tem uma. '
                    .'Se foi você, é só entrar. Se esqueceu a senha, crie uma nova.',
                'Se não foi você, ignore este e-mail: nada mudou na sua conta.',
            ],
            LinkDoSite::pagina('/entrar'),
            'Entrar',
        );
        $this->linkSenha = LinkDoSite::pagina('/esqueci-senha');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ja-tem-conta',
            text: 'emails.ja-tem-conta-texto',
            with: [
                'paragrafos' => $this->paragrafos,
                'linkEntrar' => $this->link,
                'linkSenha' => $this->linkSenha,
                'motivo' => $this->motivo,
            ],
        );
    }
}
