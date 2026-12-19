<?php

namespace App\Mail;

use App\Models\PedidoExclusao;
use App\Models\Usuario;
use Illuminate\Mail\Mailables\Content;

/** DA11: vai à agência (o endereço do suporte, P5), nunca à pessoa. Diz quem pediu, quando, o motivo e as fazendas dela. */
class PedidoDeExclusao extends EmailDaConta
{
    /**
     * @param  list<string>  $fazendas  "Fazenda Boa Esperança (dono)"
     */
    public function __construct(Usuario $conta, PedidoExclusao $pedido, array $fazendas, bool $motorista = false)
    {
        $motivo = trim((string) $pedido->motivo);

        parent::__construct(
            "Pedido de exclusão de dados: {$conta->nome} (conta {$conta->id})",
            [
                "A conta {$conta->id}, {$conta->nome}, {$conta->email}, pediu a exclusão dos dados em ".self::quando($pedido->created_at).'.',
                'Motivo: '.($motivo === '' ? 'não informado' : $motivo),
                'Fazendas em que tem papel: '.($fazendas === [] ? 'nenhuma' : implode('; ', $fazendas)).'.',
                $motorista
                    ? 'Tem cadastro de motorista: CPF, CNH, placa e telefone guardados. Isso entra na resposta ao pedido.'
                    : 'Não tem cadastro de motorista.',
                'Nada foi apagado. Responder pelo e-mail da pessoa depois da orientação do advogado (D6, INV-025).',
            ],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.pedido-de-exclusao',
            text: 'emails.pedido-de-exclusao-texto',
            with: ['paragrafos' => $this->paragrafos],
        );
    }
}
