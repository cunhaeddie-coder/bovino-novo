<?php

namespace App\Mail;

use App\Models\Convite as ConviteDaFazenda;
use App\Models\Fazenda;
use App\Models\Usuario;
use App\Support\Genero;
use App\Support\HojeDaFazenda;
use App\Support\LinkDoSite;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Support\Carbon;

/**
 * DA11 (plano do site): o convite para a equipe de uma fazenda. Vai ao e-mail do convite, com o link do site e o token.
 * O papel sai sem gênero ("como produtor"), porque o convite é de um e-mail, não de uma conta (PR4, 11/12/2026).
 * O "vale até" sai no horário da fazenda. O convite de produtor traz a frase do papel de produtor no lugar da do gerente.
 */
class Convite extends EmailDaConta
{
    public function __construct(ConviteDaFazenda $convite, Fazenda $fazenda, Usuario $convidadoPor, string $token)
    {
        $primeiroNome = explode(' ', trim($convite->nome))[0];
        $papel = mb_strtolower(Genero::papel($convite->papel, null));
        $frase = match ($convite->papel) {
            'dono' => 'Com o papel de produtor, você também cuida da equipe e dos dados da fazenda.',
            'vaqueiro' => 'Como vaqueiro, você pesa no curral e conta o que viu no campo, mesmo sem sinal. O produtor ou o gerente confere o que você manda antes de entrar.',
            default => 'Como gerente, você registra e consulta toda a operação da fazenda.',
        };

        parent::__construct(
            "{$convidadoPor->nome} convidou você para a {$fazenda->nome}",
            [
                "Olá, {$primeiroNome}. {$convidadoPor->nome} convidou você para a equipe da {$fazenda->nome}, no Bovino, como {$papel}. {$frase}",
                'O convite vale até '.Carbon::createFromFormat('Y-m-d', HojeDaFazenda::de($fazenda)->diaDe($convite->expira_em))->format('d/m/Y')." e serve uma vez só. Se você não conhece {$convidadoPor->nome} ou não esperava este convite, ignore este e-mail.",
            ],
            LinkDoSite::para('/convite', $token),
            'Ver o convite',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.convite',
            text: 'emails.convite-texto',
            with: [
                'paragrafos' => $this->paragrafos,
                'link' => $this->link,
                'botao' => $this->botao,
                'motivo' => $this->motivo,
            ],
        );
    }
}
