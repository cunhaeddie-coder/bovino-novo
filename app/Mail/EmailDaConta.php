<?php

namespace App\Mail;

use App\Models\Usuario;
use App\Support\HorarioDaFazenda;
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

    /** "Ana" de "Ana Ribeiro": o e-mail trata a pessoa pelo primeiro nome. */
    protected static function primeiroNome(Usuario $usuario): string
    {
        return explode(' ', trim($usuario->nome))[0];
    }

    /** "02/12/2026, às 14:05", no horário de Brasília (a conta não tem fazenda, logo não tem horário próprio). */
    protected static function quando(\DateTimeInterface $instante): string
    {
        $data = HorarioDaFazenda::emBrasilia($instante);

        return $data->format('d/m/Y').', às '.$data->format('H:i');
    }

    /** "an***@exemplo.com": o e-mail da pessoa aparece mascarado quando o aviso vai para outro endereço. */
    protected static function mascarar(string $email): string
    {
        [$local, $dominio] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, mb_strlen($local) > 2 ? 2 : 1).'***@'.$dominio;
    }

    /** "1 hora", "24 horas". */
    protected static function horas(int $horas): string
    {
        return $horas.($horas === 1 ? ' hora' : ' horas');
    }

    /** O endereço do suporte (P5), ou nada enquanto não estiver configurado. */
    protected static function suporte(): ?string
    {
        return config('bovino.email.suporte') ?: null;
    }
}
