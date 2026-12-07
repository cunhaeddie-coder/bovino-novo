<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Base dos e-mails da conta (DA4): põe o prefixo de ambiente no assunto e usa o layout
 * em HTML (`emails.layout`) e a versão em texto (`emails.layout-texto`), com o mesmo link nos dois.
 * Os Mailables de cada e-mail estendem esta classe e montam os textos (DA11 do plano do site).
 */
class EmailDaConta extends Mailable
{
    /**
     * @param  list<string>  $paragrafos
     */
    public function __construct(
        public string $assunto,
        public array $paragrafos,
        public ?string $link = null,
        public ?string $botao = null,
        public ?string $motivo = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) config('mail.from.name')),
            subject: (string) config('bovino.email.prefixo_assunto').$this->assunto,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.conta',
            text: 'emails.conta-texto',
            with: [
                'paragrafos' => $this->paragrafos,
                'link' => $this->link,
                'botao' => $this->botao,
                'motivo' => $this->motivo,
            ],
        );
    }
}
