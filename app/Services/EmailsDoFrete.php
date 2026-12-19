<?php

namespace App\Services;

use App\Mail\ContratacaoDesfeita;
use App\Mail\LanceNaoEscolhido;
use App\Mail\MotoristaAprovado;
use App\Mail\MotoristaContratado;
use App\Mail\MotoristaReprovado;
use App\Mail\NovoLanceNoFrete;
use App\Mail\PedidoDeFreteCancelado;
use App\Models\EventoDominio;
use App\Models\Motorista;
use App\Models\OrdemFrete;
use App\Models\Papel;
use App\Models\PropostaFrete;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Os e-mails do frete (desenho 17, FM2, FM3, FM5, FM6). Sempre chamados DEPOIS do commit, fora da transação, e nunca desfazem o
 * fato: o e-mail que falha só deixa uma linha no registro, no molde do `ConviteService::enviarEmail`.
 */
class EmailsDoFrete
{
    public function novoLance(PropostaFrete $lance): void
    {
        $lance->loadMissing(['ordemFrete', 'motorista.usuario']);
        $ordem = $lance->ordemFrete;
        $mail = new NovoLanceNoFrete($lance, $ordem, (string) $lance->motorista->usuario->nome);
        foreach ($this->quemRecebeOLance($ordem) as $endereco) {
            $this->enviar($endereco, $mail);
        }
    }

    public function motoristaAprovado(Motorista $motorista): void
    {
        $this->enviar($motorista->usuario?->email, new MotoristaAprovado);
    }

    public function motoristaReprovado(Motorista $motorista): void
    {
        $this->enviar($motorista->usuario?->email, new MotoristaReprovado((string) $motorista->motivo_reprovacao));
    }

    public function contratado(OrdemFrete $ordem): void
    {
        $ordem->loadMissing(['motorista.usuario', 'fazenda']);
        $this->enviar($ordem->motorista->usuario?->email, new MotoristaContratado($ordem, $ordem->fazenda));
    }

    /** @param  iterable<PropostaFrete>  $naoEscolhidos */
    public function naoEscolhidos(OrdemFrete $ordem, iterable $naoEscolhidos): void
    {
        foreach ($naoEscolhidos as $lance) {
            $lance->loadMissing('motorista.usuario');
            $this->enviar($lance->motorista->usuario?->email, new LanceNaoEscolhido($lance, $ordem));
        }
    }

    /** @param  iterable<PropostaFrete>  $recusados */
    public function pedidoCancelado(OrdemFrete $ordem, iterable $recusados): void
    {
        foreach ($recusados as $lance) {
            $lance->loadMissing('motorista.usuario');
            $this->enviar($lance->motorista->usuario?->email, new PedidoDeFreteCancelado($ordem));
        }
    }

    public function contratacaoDesfeita(OrdemFrete $ordem): void
    {
        $ordem->loadMissing(['motorista.usuario', 'fazenda']);
        $this->enviar($ordem->motorista->usuario?->email, new ContratacaoDesfeita($ordem, $ordem->fazenda));
    }

    /**
     * FM5 = A: quem pediu o frete; se saiu da equipe, os donos. O pedido é achado pelo evento `ordem_frete_solicitada`.
     *
     * @return list<string>
     */
    private function quemRecebeOLance(OrdemFrete $ordem): array
    {
        $solicitante = EventoDominio::where('fazenda_id', $ordem->fazenda_id)
            ->where('chave_idempotencia', $ordem->chave_idempotencia.':evento')->where('tipo', 'ordem_frete_solicitada')->value('usuario_id');

        $papeis = Papel::ativos()->where('fazenda_id', $ordem->fazenda_id)->with('usuario')->get();
        $pediu = $solicitante === null ? null : $papeis->firstWhere('usuario_id', $solicitante);
        $destinatarios = $pediu !== null ? collect([$pediu]) : $papeis->where('papel', 'dono');

        return $destinatarios->map(fn (Papel $p) => $p->usuario?->email)->filter()->unique()->values()->all();
    }

    private function enviar(?string $destino, object $email): void
    {
        if ($destino === null || $destino === '') {
            return;
        }

        try {
            Mail::to($destino)->send($email);
        } catch (Throwable $erro) {
            Log::warning('Falha ao enviar o e-mail '.class_basename($email).': '.$erro->getMessage());
        }
    }
}
